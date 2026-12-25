<?php
declare(strict_types=1);

// Application configuration
const APP_NAME = 'EventHub';
const APP_TIMEZONE = 'Asia/Manila';

// Login lockout policy (FRS FR-02)
const MAX_ATTEMPTS = 5;
const LOCK_MINUTES = 15;

// Base URL path (e.g. '/eventhub'). Adjust if you rename the folder under htdocs.
const APP_BASE_PATH = '/eventhub';

// Institutional email domain restriction for registering users
const ALLOWED_EMAIL_DOMAIN = 'evsu.edu.ph';

// Email / Gmail SMTP settings:
// Sender Gmail account used for OTPs, login credentials, confirmations, and reminders.
const MAIL_SEND_ENABLED = true;
const MAIL_DRIVER       = 'smtp'; // 'smtp' (recommended for Gmail) or 'mail'
const MAIL_FROM_ADDRESS = 'eventhub2000@gmail.com';
const MAIL_FROM_NAME    = 'EventHub';

// Gmail SMTP configuration (requires 2-Step Verification + a 16-character App Password):
// 1. Go to https://myaccount.google.com/security on eventhub2000@gmail.com
// 2. Enable 2-Step Verification, then create an App Password for "Mail"
// 3. Paste the 16-character App Password below (spaces are automatically ignored).
const SMTP_HOST         = 'smtp.gmail.com';
const SMTP_PORT         = 587;
const SMTP_ENCRYPTION   = 'tls'; // 'tls' (STARTTLS on port 587) or 'ssl' (port 465)
const SMTP_USER         = 'eventhub2000@gmail.com';
const SMTP_PASS         = 'aihcvquzgqrxnjsm';

// Password reset token & OTP expiry (minutes)
const RESET_TOKEN_MINUTES = 60;
const OTP_EXPIRY_MINUTES  = 10;

// Shared event categories
const EVENT_CATEGORIES = [
    'Workshop',
    'Seminar',
    'Conference',
    'Cultural',
    'Sports',
    'Club Activity',
    'Competition',
    'General',
];

date_default_timezone_set(APP_TIMEZONE);
