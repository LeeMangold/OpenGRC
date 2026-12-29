<?php

namespace App\Console\Commands;

use App\Console\Concerns\SetsFilePermissions;
use App\Services\EnvFileWriter;
use App\Services\PrivateFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class Install extends Command
{
    use SetsFilePermissions;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'opengrc:install {--unattended : Run the installer non-interactively}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install OpenGRC';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // The administrator's password is only ever printed, so it would be lost.
        if ($this->option('unattended') && ($this->output->isQuiet() || $this->output->isSilent())) {
            $this->output->getErrorStyle()->writeln(
                'An unattended installation prints the password of the administrator. Run it without --quiet or --silent.',
                OutputInterface::VERBOSITY_SILENT,
            );

            return self::FAILURE;
        }

        // Other accounts get no access to what is created here. After set_permissions the
        // directory itself is closed to them, and the web server's group needs to write to storage.
        $umask = umask((fileperms(base_path()) & 07777) === 02750 ? 0002 : 0027);

        try {
            $this->install();
        } finally {
            umask($umask);
        }

        return self::SUCCESS;
    }

    private function install(): void
    {
        // Copy .env.example to .env if it doesn't exist.
        $envPath = app()->environmentFilePath();
        if (! file_exists($envPath)) {
            PrivateFile::create($envPath, (string) file_get_contents(base_path('.env.example')));
        } else {
            // It gets the application key and the database password below.
            PrivateFile::close($envPath);
        }

        // Check if running in unattended mode.
        if ($this->option('unattended')) {
            $this->info('Running unattended installation with default settings.');

            // Use SQLite as the database.
            $db_driver = 'sqlite';
            $db_database = database_path('opengrc.sqlite');
            $db_host = '';
            $db_port = '';
            $db_username = '';
            $db_password = '';

            // Nobody else may know the password of the administrator.
            $email = 'admin@example.com';
            $password = bin2hex(random_bytes(12));

            // Set default site settings.
            $site_name = 'OpenGRC';
            $site_url = 'https://opengrc.test';
        } else {
            // Interactive mode: prompt for database driver.
            $db_driver = select(
                label: 'Choose a database driver',
                options: ['mysql', 'sqlite', 'pgsql'],
                default: 'sqlite',
                hint: 'SQLite is the simplest option for most users'
            );

            if ($db_driver === 'mysql') {
                $db_host = $this->ask('Enter the database host', '127.0.0.1');
                $db_port = $this->ask('Enter the database port', '3306');
                $db_database = $this->ask('Enter the database name', 'opengrc');
                $db_username = $this->ask('Enter the database username', 'root');
                $db_password = $this->secret('Enter the database password');
            } elseif ($db_driver === 'pgsql') {
                $db_host = $this->ask('Enter the database host', '127.0.0.1');
                $db_port = $this->ask('Enter the database port', '5432');
                $db_database = $this->ask('Enter the database name', 'opengrc');
                $db_username = $this->ask('Enter the database username', 'postgres');
                $db_password = $this->secret('Enter the database password');
            } elseif ($db_driver === 'sqlite') {
                $db_database = database_path('opengrc.sqlite');
                $db_host = '';
                $db_port = '';
                $db_username = '';
                $db_password = '';
            }

            // Prompt for Admin user details.
            $email = text(
                label: 'Enter the Email Address for the Admin user',
                default: 'admin@example.com',
                hint: 'This will also be the username for the Admin user'
            );
            $password = password(
                label: 'What is your password?',
                placeholder: 'password',
                required: true,
                hint: 'Minimum 8 characters.'
            );

            // Prompt for Site settings.
            $site_name = text(
                label: 'Enter the Site Name',
                default: 'OpenGRC',
                required: true,
                hint: 'This will be displayed in the header of the site'
            );
            $site_url = text(
                label: 'Enter the Site URL',
                default: 'https://opengrc.test',
                required: true,
                hint: 'This will be used in emails and other places'
            );
        }

        // Generate the application key.
        $this->info('Generating application security key');
        $this->call('key:generate');

        // Update the .env file with database details.
        $this->info('Updating the .env file');
        $this->updateEnv([
            'DB_CONNECTION' => $db_driver,
            'DB_HOST' => $db_host,
            'DB_PORT' => $db_port,
            'DB_DATABASE' => $db_database,
            'DB_USERNAME' => $db_username,
            'DB_PASSWORD' => $db_password,
        ]);

        // Update the config repository manually.
        config([
            'database.default' => $db_driver,
            "database.connections.$db_driver.host" => $db_host,
            "database.connections.$db_driver.port" => $db_port,
            "database.connections.$db_driver.database" => $db_database,
            "database.connections.$db_driver.username" => $db_username,
            "database.connections.$db_driver.password" => $db_password,
            'app.env' => 'local',
        ]);

        // If using SQLite, remove any existing database file and create a new one.
        if ($db_driver === 'sqlite') {
            if (file_exists($db_database)) {
                $this->info('Removing existing SQLite database');
                unlink($db_database);
            }
            PrivateFile::create($db_database);
        }

        // Purge any existing database connections to ensure fresh connection to new file
        DB::purge();

        // Clear the config cache to pick up new .env settings.
        $this->call('config:clear');

        // Run migrations to create database tables.
        $this->info('Creating database tables');
        $this->call('migrate', ['--force']);

        // Create the admin user.
        $this->call('opengrc:create-user', [
            'email' => $email,
            'password' => $password,
            '--require-password-reset' => $this->option('unattended'),
        ]);

        // Seed the database with default settings and role/permissions.
        $this->info('Seeding the database with defaults');
        $this->call('db:seed', ['--class' => 'SettingsSeeder']);
        $this->call('db:seed', ['--class' => 'RolePermissionSeeder']);

        // Built-in vendor survey templates need an existing user as their creator,
        // so they are seeded here rather than by their migrations.
        $this->call('db:seed', ['--class' => 'VendorSurveyTemplatesSeeder']);

        // Set the site name and URL.
        $this->call('settings:set', [
            'key' => 'general.name',
            'value' => $site_name,
        ]);
        $this->call('settings:set', [
            'key' => 'general.url',
            'value' => $site_url,
        ]);
        $this->call('settings:set', [
            'key' => 'storage.driver',
            'value' => 'private',
        ]);

        // Update .env with site settings.
        $this->updateEnv([
            'APP_NAME' => $site_name,
            'APP_URL' => $site_url,
        ]);

        // Link public storage to public folder.
        $this->info('Linking public storage to public folder');
        $this->call('storage:link');

        // Build front-end assets.
        $this->info('Building Front-End assets');
        exec('umask g-w; npm install && npm run build');

        // Give the web server access, and other accounts none.
        if (PHP_OS == 'Linux') {
            $this->info('Setting filesystem permissions');
            $unattended = $this->option('unattended') || ! $this->input->isInteractive();

            if (! $this->setFilePermissions(fresh: true, unattended: $unattended)) {
                $this->warn('OpenGRC is installed, but its file permissions are not finished. Follow the instructions above.');
            }
        } else {
            $this->warn('Change the file system permissions for least privilege based on your own system.');
        }

        $this->info('########################################');
        $this->info('OpenGRC has been installed successfully!');
        $this->info('########################################');

        // Last, so that the output of the steps above doesn't hide it.
        if ($this->option('unattended')) {
            $this->newLine();
            $this->line('Sign in with this account and choose your own password:');
            $this->newLine();
            $this->line("  Email:    {$email}");
            $this->line("  Password: {$password}");
            $this->newLine();
            $this->line('The password is shown only this once.');
        }
    }

    /**
     * Update the .env file with the given key-value pairs.
     */
    protected function updateEnv(array $data): void
    {
        EnvFileWriter::forApplication()->write($data, createMissing: false);
    }
}
