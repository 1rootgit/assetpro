<?php
declare(strict_types=1);

/**
 * AssetPro — configuration
 */
const APP_NAME = 'AssetPro';

/**
 * Public base URL used inside QR codes (no trailing slash).
 * Leave empty to auto-detect (works on a local network).
 * With ngrok / a reverse proxy, put the public address, e.g.
 *   'https://abc-123.ngrok-free.app/assetpro'
 */
const APP_BASE_URL = '';

const DB_HOST = '127.0.0.1';
const DB_NAME = 'assetpro';
const DB_USER = 'root';
const DB_PASS = '';

const APP_TIMEZONE = 'Africa/Algiers';
const APP_DEBUG    = false;   // true = show technical errors on screen
