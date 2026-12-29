#!/bin/bash
clear

echo -e "                 \033[34m+++++++++++++++++++\033[96mx≈≈≈≈≈\033[0m"
echo -e "                \033[34m+++++++++++++++++++\033[96m÷≈≈≈≈≈\033[0m"
echo -e "               \033[34m+++++              \033[96m≈≈≈≈≈≈\033[0m"
echo -e "              \033[34m+++++              \033[96m≈≈≈≈≈\033[0m"
echo -e "             \033[34m+++++              \033[96m≈≈≈≈≈\033[0m"
echo -e "            \033[34m+++++              \033[96m≈≈≈≈≈\033[0m"
echo -e "           \033[34m+++++\033[96m-≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈\033[0m"
echo -e "          \033[34m+++++\033[96m≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈\033[0m"
echo -e "         \033[34m+++++\033[96m≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈≈\033[0m"
echo -e "          \033[34m+++++     \033[36m×××××××××××××××××××××\033[0m"
echo -e "           \033[34m+++++   \033[36m×××××××××××××××××××××××\033[0m"
echo -e "            \033[34m+++++ \033[36m×××××               ×××××\033[0m"
echo -e "             \033[34m+++++\033[36m××××              +++××××××\033[0m"
echo -e "              \033[34m+++++-×              \033[36m++++x××××××\033[0m"
echo -e "               \033[34m++++++++++++++++++++++  \033[36mx××××÷\033[0m"
echo -e "                \033[34m+++++++++++++++++++++     \033[36mx××××\033[0m"
echo -e "                 \033[34m+++++++++++++++++++       \033[36m÷÷x××\033[0m"
echo ""
echo ""
echo -e "  \033[36m ██████╗ ██████╗ ███████╗███╗   ██╗ ██████╗ ██████╗  ██████╗"
echo -e "  ██╔═══██╗██╔══██╗██╔════╝████╗  ██║██╔════╝ ██╔══██╗██╔════╝"
echo -e "  ██║   ██║██████╔╝█████╗  ██╔██╗ ██║██║  ███╗██████╔╝██║"
echo -e "  ██║   ██║██╔═══╝ ██╔══╝  ██║╚██╗██║██║   ██║██╔══██╗██║"
echo -e "  ╚██████╔╝██║     ███████╗██║ ╚████║╚██████╔╝██║  ██║╚██████╗"
echo -e "   ╚═════╝ ╚═╝     ╚══════╝╚═╝  ╚═══╝ ╚═════╝ ╚═╝  ╚═╝ ╚═════╝\033[0m"


echo ""
echo -e "################################################################"
echo -e "##                      OPENGRC UPDATER                       ##"
echo -e "################################################################"

echo ""
read -p "Press any key to Continue, or Ctrl+C to quit " choice

echo ""
echo -e "################################################################"
echo ""

# Only this account may change new code. Other accounts can read it unless set_permissions has
# closed this directory; the web server may depend on that until then.
umask 022

## Trash dynamic files
git stash

## Pull the latest changes
echo "Pulling the latest changes..."
git pull

## Run Composer
echo "Installing Composer Dependencies..."
composer install --no-interaction

## Migrate the database
echo "Migrating the database..."
php artisan migrate

## Replace any account password that is still a published default. Asks nothing, and prints
## the new password once per account it changes.
echo "Checking for default passwords..."
ROTATE_FAILED=0
php artisan opengrc:rotate-default-admin-password --password-only || ROTATE_FAILED=1

## Move uploads of internal records that older versions stored in public storage
SECURE_FILES_FAILED=0
php artisan opengrc:secure-files || SECURE_FILES_FAILED=1

## Clear Caches
echo "Clear Caches"
php artisan cache:clear

# Check and create storage symlink if needed
echo "Checking storage symlink..."
if [ ! -L "public/storage" ]; then
    echo "Creating storage symlink..."
    php artisan storage:link
else
    echo "Storage symlink already exists"
fi

# Build the Frontend
echo "Installing npm dependencies..."
npm install

echo "Building the frontend..."
npm run build

# Last, so that it covers the files created above
echo "Checking file permissions..."
PERMISSIONS_STATUS=0
if [ -t 0 ]; then
    bash ./set_permissions || PERMISSIONS_STATUS=$?
else
    bash ./set_permissions --non-interactive || PERMISSIONS_STATUS=$?
fi

echo ""
echo "If an account password was replaced above, note the new one now. It is not shown again."

if [ "$SECURE_FILES_FAILED" = "1" ]; then
    echo "Warning: some uploaded files are still in public storage, where anyone with the address can open them." >&2
    echo "To see why and try again, run: php artisan opengrc:secure-files" >&2
fi

if [ "$ROTATE_FAILED" = "1" ]; then
    echo "Error: the check for default passwords failed, so an account may still use one." >&2
    echo "Fix the error shown above, then run: php artisan opengrc:rotate-default-admin-password" >&2
    exit 1
fi

if [ "$PERMISSIONS_STATUS" != "0" ]; then
    echo "The update is installed, but its file permissions need attention: see the warning above." >&2
fi

# 2 means that set_permissions said what is left to do; anything else is an error
if [ "$PERMISSIONS_STATUS" != "0" ] && [ "$PERMISSIONS_STATUS" != "2" ]; then
    exit 1
fi
