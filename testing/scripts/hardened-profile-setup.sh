#!/bin/sh
# Run only after mutable smoke in the isolated disposable Compose stack.
set -eu
wp_path=/var/www/html

wp config set KILN_MCP_READ_ONLY true --raw --allow-root --path="$wp_path" --type=constant
wp config set DISALLOW_FILE_MODS true --raw --allow-root --path="$wp_path" --type=constant
wp config set DISALLOW_FILE_EDIT true --raw --allow-root --path="$wp_path" --type=constant

# Reproduce the production ownership boundary, not a production server.
chown root:root "$wp_path" "$wp_path/wp-content"
chmod 0755 "$wp_path" "$wp_path/wp-content"
find "$wp_path" -maxdepth 1 -type f -exec chown root:root {} +
find "$wp_path" -maxdepth 1 -type f -exec chmod go-w {} +
for directory in wp-admin wp-includes wp-content/plugins wp-content/themes wp-content/mu-plugins; do
  chown -R root:root "$wp_path/$directory"
  chmod -R go-w "$wp_path/$directory"
done
chown root:www-data "$wp_path/wp-config.php"
chmod 0640 "$wp_path/wp-config.php"
