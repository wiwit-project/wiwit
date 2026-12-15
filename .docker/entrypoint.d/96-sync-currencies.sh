#!/bin/sh

# Check if the artisan file exists
if [ ! -f "$APP_BASE_DIR/artisan" ]; then
    echo "❌ Artisan file not found in $APP_BASE_DIR"
    exit 1
fi

echo "💱 Syncing currencies..."
php "$APP_BASE_DIR/artisan" currencies:sync || echo "⚠️ Currency sync failed, keeping the existing list"
exit 0
