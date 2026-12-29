<?php

namespace Tests\Unit;

use App\Services\EnvFileWriter;
use Dotenv\Dotenv;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class EnvFileWriterTest extends TestCase
{
    private const CONTENTS = "# AWS_BUCKET=example\nAPP_NAME=\"Open GRC\"\nAWS_BUCKET=old\n\nMAIL_FROM_NAME=\"\${APP_NAME}\"\nNOT_AWS_BUCKET=keep\n";

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($this->path, self::CONTENTS);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    private function writer(): EnvFileWriter
    {
        return new EnvFileWriter($this->path);
    }

    private function contents(): string
    {
        return (string) file_get_contents($this->path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function values(): array
    {
        return [
            'plain' => ['my-bucket.example_1'],
            'secret with slash and plus' => ['wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY='],
            'empty' => [''],
            'zero' => ['0'],
            'double quote' => ['a"b'],
            'only a double quote' => ['"'],
            'wrapped in double quotes' => ['"abc"'],
            'wrapped in single quotes' => ["'abc'"],
            'single quote' => ["O'Brien"],
            'backslash' => ['a\\b'],
            'trailing backslash' => ['abc\\'],
            'two trailing backslashes' => ['abc\\\\'],
            'backslash then quote' => ['a\\"b'],
            'literal escape sequence' => ['a\\nAPP_DEBUG=true'],
            'regex back references' => ['$1 \\1 ${1} $0'],
            'dollar' => ['pa$$word$'],
            'variable interpolation' => ['${APP_NAME}'],
            'escaped interpolation' => ['\\${APP_NAME}'],
            'hash' => ['abc#def'],
            'hash after space' => ['abc #def'],
            'leading and trailing spaces' => ['  abc  '],
            'inner spaces' => ['Open GRC Corp'],
            'equals' => ['a=b=c'],
            'equals then quote' => ['a="b'],
            'export' => ['export APP_DEBUG=true'],
            'unicode' => ['Zoë 株式会社 🔒'],
            'non-breaking space' => ["a\u{00A0}b"],
            'over a thousand characters' => [str_repeat('aB3/', 700)],
            'over a thousand quoted characters' => [str_repeat('a b"', 700)],
        ];
    }

    #[Test]
    #[DataProvider('values')]
    public function a_value_is_parsed_back_exactly_and_nothing_else_changes(string $value): void
    {
        $this->writer()->write(['AWS_BUCKET' => $value, 'AWS_SECRET_ACCESS_KEY' => $value]);

        $this->assertSame([
            'APP_NAME' => 'Open GRC',
            'AWS_BUCKET' => $value,
            'MAIL_FROM_NAME' => 'Open GRC',
            'NOT_AWS_BUCKET' => 'keep',
            'AWS_SECRET_ACCESS_KEY' => $value,
        ], Dotenv::parse($this->contents()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeValues(): array
    {
        return [
            'line feed' => ["bucket\nAPP_CONFIG_CACHE=/tmp/x.php"],
            'carriage return' => ["bucket\rAPP_CONFIG_CACHE=/tmp/x.php"],
            'carriage return and line feed' => ["bucket\r\nAPP_CONFIG_CACHE=/tmp/x.php"],
            'closing quote and line feed' => ["bucket\"\nAPP_CONFIG_CACHE=\"/tmp/x.php"],
            'trailing line feed' => ["bucket\n"],
            'leading line feed' => ["\nAPP_DEBUG=true"],
            'null byte' => ["bucket\0"],
            'tab' => ["buc\tket"],
            'escape' => ["\e[31mbucket"],
            'delete' => ["bucket\x7F"],
            'next line' => ["bucket\u{0085}APP_DEBUG=true"],
            'line separator' => ["bucket\u{2028}APP_DEBUG=true"],
            'paragraph separator' => ["bucket\u{2029}APP_DEBUG=true"],
            'invalid utf-8' => ["bucket\xFF"],
        ];
    }

    #[Test]
    #[DataProvider('unsafeValues')]
    public function an_unsafe_value_is_refused_before_anything_is_written(string $value): void
    {
        try {
            $this->writer()->write(['APP_NAME' => 'changed', 'AWS_BUCKET' => $value]);
            $this->fail('The value was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('AWS_BUCKET', $e->getMessage());
            $this->assertStringNotContainsString('bucket', $e->getMessage());
        }

        $this->assertSame(self::CONTENTS, $this->contents());
    }

    /**
     * @return array<string, array{string|int}>
     */
    public static function invalidKeys(): array
    {
        return [
            'empty' => [''],
            'numeric' => [0],
            'lower case' => ['aws_bucket'],
            'leading digit' => ['1AWS'],
            'leading underscore' => ['_AWS'],
            'space' => ['AWS BUCKET'],
            'equals' => ['AWS=x'],
            'regex' => ['.*'],
            'trailing line feed' => ["AWS_BUCKET\n"],
            'embedded entry' => ["APP_DEBUG=true\nAWS_BUCKET"],
        ];
    }

    #[Test]
    #[DataProvider('invalidKeys')]
    public function an_invalid_name_is_refused_before_anything_is_written(string|int $key): void
    {
        try {
            $this->writer()->write(['APP_NAME' => 'changed', $key => 'value']);
            $this->fail('The name was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame(self::CONTENTS, $this->contents());
        }
    }

    #[Test]
    public function a_value_that_is_not_scalar_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->writer()->write(['AWS_BUCKET' => ['a']]);
    }

    #[Test]
    public function comments_blank_lines_order_and_other_variables_are_preserved(): void
    {
        $this->writer()->write(['AWS_BUCKET' => 'new', 'AWS_DEFAULT_REGION' => null]);

        $this->assertSame(
            str_replace("\nAWS_BUCKET=old\n", "\nAWS_BUCKET=new\n", self::CONTENTS)."AWS_DEFAULT_REGION=\n",
            $this->contents(),
        );
    }

    #[Test]
    public function missing_variables_are_only_added_on_request(): void
    {
        $this->writer()->write(['AWS_BUCKET' => 'new', 'DB_HOST' => 'db'], createMissing: false);

        $this->assertSame(str_replace("\nAWS_BUCKET=old\n", "\nAWS_BUCKET=new\n", self::CONTENTS), $this->contents());
    }

    #[Test]
    public function a_variable_is_added_on_its_own_line_when_the_file_does_not_end_with_one(): void
    {
        file_put_contents($this->path, 'APP_NAME=a # comment');

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("APP_NAME=a # comment\nAWS_BUCKET=new\n", $this->contents());
    }

    #[Test]
    public function every_duplicate_is_replaced(): void
    {
        file_put_contents($this->path, "AWS_BUCKET=a\r\nAPP_NAME=b\r\nAWS_BUCKET=\"c d\"\r\n");

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("AWS_BUCKET=new\r\nAPP_NAME=b\r\nAWS_BUCKET=new\r\n", $this->contents());
    }

    #[Test]
    public function exported_and_spaced_assignments_are_replaced_too(): void
    {
        file_put_contents($this->path, "AWS_BUCKET=old\nexport AWS_BUCKET=older\n AWS_BUCKET = oldest\n");

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("AWS_BUCKET=new\nAWS_BUCKET=new\nAWS_BUCKET=new\n", $this->contents());
    }

    #[Test]
    public function a_multi_line_value_is_replaced_as_a_whole(): void
    {
        file_put_contents($this->path, "AWS_BUCKET=\"a\nAPP_DEBUG=true\nb\"\nAPP_NAME=c\n");

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("AWS_BUCKET=new\nAPP_NAME=c\n", $this->contents());
    }

    #[Test]
    public function text_inside_another_multi_line_value_is_not_mistaken_for_a_variable(): void
    {
        file_put_contents($this->path, "CERT=\"a\nAWS_BUCKET=inside\nb\"\n");

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("CERT=\"a\nAWS_BUCKET=inside\nb\"\nAWS_BUCKET=new\n", $this->contents());
    }

    #[Test]
    public function a_quote_in_a_comment_does_not_start_a_multi_line_value(): void
    {
        file_put_contents($this->path, "# OLD=\"a\nAWS_BUCKET=b\nAPP_NAME=\"c\"\n");

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("# OLD=\"a\nAWS_BUCKET=new\nAPP_NAME=\"c\"\n", $this->contents());
    }

    #[Test]
    public function a_quote_that_is_never_closed_does_not_swallow_the_rest_of_the_file(): void
    {
        file_put_contents($this->path, "AWS_BUCKET=\"a\nAPP_NAME=c\n");

        $this->writer()->write(['AWS_BUCKET' => 'new']);

        $this->assertSame("AWS_BUCKET=new\nAPP_NAME=c\n", $this->contents());
    }

    #[Test]
    public function the_file_is_updated_in_place(): void
    {
        chmod($this->path, 0640);
        $inode = fileinode($this->path);

        $this->writer()->write(['APP_NAME' => 'a']);

        clearstatcache();
        $this->assertSame($inode, fileinode($this->path));
        $this->assertSame(0640, fileperms($this->path) & 0777);
        $this->assertStringStartsWith("# AWS_BUCKET=example\nAPP_NAME=a\n", $this->contents());
        $this->assertStringEndsWith("\nNOT_AWS_BUCKET=keep\n", $this->contents());
    }

    #[Test]
    public function the_directory_does_not_have_to_be_writable(): void
    {
        $directory = sys_get_temp_dir().'/env-'.bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory.'/.env', "AWS_BUCKET=old\n");
        chmod($directory, 0500);

        try {
            (new EnvFileWriter($directory.'/.env'))->write(['AWS_BUCKET' => 'new']);

            $this->assertSame("AWS_BUCKET=new\n", file_get_contents($directory.'/.env'));
        } finally {
            chmod($directory, 0700);
            unlink($directory.'/.env');
            rmdir($directory);
        }
    }

    #[Test]
    public function a_missing_file_is_reported_and_not_created(): void
    {
        unlink($this->path);

        try {
            $this->writer()->write(['AWS_BUCKET' => 'new']);
            $this->fail('No exception was thrown.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($this->path);
        }
    }
}
