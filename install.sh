#!/bin/bash

UNATTENDED=0
for option in "$@"; do
  case "$option" in
    --unattended) UNATTENDED=1 ;;
    *)
      echo "Usage: ./install.sh [--unattended]" >&2
      exit 1
      ;;
  esac
done

# After set_permissions this directory is closed to other accounts, and new files get the web
# server's group, which needs write access to some. Otherwise close the files themselves.
if [ "$(stat -c %a . 2>/dev/null)" = "2770" ]; then umask 002; else umask 027; fi

if [ "$UNATTENDED" = "0" ]; then
  clear
fi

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
echo -e "##                  WELCOME TO OPENGRC                        ##"
echo -e "################################################################"
echo ""
echo -e "\033[5m\033[31mWarning: This installer will overwrite your current install. If"
echo -e "you are not sure that's what you want to do, stop now!\033[0m"

if [ "$UNATTENDED" = "0" ]; then
  echo ""
  read -p "Press any key to Continue, or Ctrl+C to quit " choice
fi

echo ""
echo -e "################################################################"
echo ""

# Check PHP version
php_version=$(php -r "echo PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;")
required_php="8.4"
if [[ "$(printf '%s\n' "$required_php" "$php_version" | sort -V | head -n 1)" != "$required_php" ]]; then
  echo "Checking PHP version... FAILED! PHP version 8.4 or higher is required. You have $php_version"
  exit 1
else
  echo -e "Checking PHP version... \033[32mGOOD!\033[0m"
fi

# Check PHP extensions
missing_extensions=$(php -r '
$required = ["bcmath", "ctype", "curl", "dom", "fileinfo", "gd", "iconv", "intl", "mbstring", "openssl", "pdo", "simplexml", "sodium", "tokenizer", "xml", "xmlreader", "zip"];
$missing = array_filter($required, fn ($extension) => ! extension_loaded($extension));
if (! array_filter(["pdo_mysql", "pdo_sqlite", "pdo_pgsql"], "extension_loaded")) {
    $missing[] = "a database driver (pdo_sqlite, pdo_mysql or pdo_pgsql)";
}
echo implode(", ", $missing);
')
if [[ $? -ne 0 || -n "$missing_extensions" ]]; then
  echo "Checking PHP extensions... FAILED! Missing: ${missing_extensions:-could not list the extensions}"
  echo "Install them and run this installer again. For the Ubuntu packages, see https://docs.opengrc.com/installation/"
  exit 1
else
  echo -e "Checking PHP extensions... \033[32mGOOD!\033[0m"
fi

# Check Node.js version
node_version=$(node -v | cut -c 2-)
if ! node -e 'const [major, minor] = process.versions.node.split(".").map(Number); process.exit((major === 20 && minor >= 19) || (major === 22 && minor >= 12) || major > 22 ? 0 : 1);'; then
  echo "Checking Node.js version... FAILED! Node.js 20.19+ or 22.12+ is required. You have $node_version"
  exit 1
else
  echo -e "Checking Node.js version... \033[32mGOOD!\033[0m"
fi


# Check NPM version
npm_version=$(npm -v)
required_version="9"
if [[ "$(printf '%s\n' "$required_version" "$npm_version" | sort -V | head -n 1)" != "$required_version" ]]; then
  echo "Checking NPM version... FAILED! NPM version 9 or higher is required. You have $npm_version"
  exit 1
else
  echo -e "Checking NPM version... \033[32mGOOD!\033[0m"
fi

## Run Composer
echo "Installing Composer Dependencies..."
  composer install --no-interaction

if [ "$UNATTENDED" = "1" ]; then
  php artisan opengrc:install --unattended --no-interaction
else
  php artisan opengrc:install
fi
