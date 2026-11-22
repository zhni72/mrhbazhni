<?php
/**
 * Base HTML template for Mrhbazhni booking emails.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var string $content Email content.
 * @var string $subject Email subject.
 * @var string $language Current language.
 */

$language = isset($language) ? $language : get_locale();
$dir = is_rtl() ? 'rtl' : 'ltr';

$brand_name = __('Mrhbazhni', 'mrhbazhni-booking');
$is_organized_email =
    isset($booking_type)
    && $booking_type === 'organized_trip';

$tagline = $is_organized_email
    ? __('Morocco experiences, local expertise, secure booking', 'mrhbazhni-booking')
    : __('Private Morocco tours, local guides, secure booking', 'mrhbazhni-booking');

$footer_booking_context = $is_organized_email
    ? __('This message was sent about a Mrhbazhni organized trip booking.', 'mrhbazhni-booking')
    : __('This message was sent about a Mrhbazhni private tour booking.', 'mrhbazhni-booking');
$logo_url = apply_filters('mrhba_email_logo', 'https://staging.mrhbazhni.com/wp-content/uploads/2026/04/logo-mrhbazhni-150.png');
$contact_phone = apply_filters('mrhba_contact_phone', '+212 664 906 790');
$contact_email = apply_filters('mrhba_contact_email', 'contact@mrhbazhni.com');

$navy = '#162235';
$muted = '#647086';
$red = '#c92d2d';
$gold = '#d8b46a';
$sand = '#eadfca';
$ivory = '#f8f3ea';
$white = '#ffffff';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr($language); ?>" dir="<?php echo esc_attr($dir); ?>">
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?php echo esc_html($subject); ?></title>
    <style>
        body, table, td, p, a {
            margin: 0;
            padding: 0;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }

        body {
            width: 100% !important;
            background: <?php echo $ivory; ?>;
            color: <?php echo $navy; ?>;
            font-family: Arial, Helvetica, sans-serif;
            line-height: 1.6;
            margin: 0;
            padding: 0;
        }

        img {
            border: 0;
            display: block;
            outline: none;
            text-decoration: none;
        }

        a {
            color: <?php echo $red; ?>;
        }

        .email-outer {
            background: <?php echo $ivory; ?>;
            padding: 28px 14px;
        }

        .email-container {
            width: 100%;
            max-width: 600px;
            margin: 0 auto;
            background: <?php echo $white; ?>;
            border: 1px solid <?php echo $sand; ?>;
            border-radius: 22px;
            overflow: hidden;
            box-shadow: 0 18px 42px rgba(22, 34, 53, 0.10);
        }

        .email-header {
            background: <?php echo $navy; ?>;
            color: <?php echo $white; ?>;
            padding: 30px 26px 28px;
            text-align: center;
            border-bottom: 4px solid <?php echo $gold; ?>;
        }

        .logo {
            width: 96px;
            height: 96px;
            margin: 0 auto 16px;
            border-radius: 50%;
        }

        .email-header h1 {
            color: <?php echo $white; ?>;
            font-size: 25px;
            font-weight: 700;
            line-height: 1.25;
            margin: 0;
        }

        .email-header p {
            color: #d9e1ed;
            font-size: 14px;
            margin: 10px 0 0;
        }

        .email-content {
            padding: 30px 28px;
        }

        .email-content h2,
        .email-content h3,
        .email-content h4 {
            color: <?php echo $navy; ?>;
            line-height: 1.25;
            margin: 0 0 14px;
        }

        .email-content p {
            color: <?php echo $navy; ?>;
            font-size: 15px;
            margin: 0 0 16px;
        }

        .email-kicker {
            color: <?php echo $gold; ?>;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.12em;
            margin: 0 0 8px;
            text-transform: uppercase;
        }

        .email-card,
        .tour-details,
        .info-box,
        .warning,
        .success,
        .alert {
            background: #fffaf2;
            border: 1px solid <?php echo $sand; ?>;
            border-radius: 18px;
            margin: 20px 0;
            padding: 20px;
        }

        .success {
            border-color: #b9d8c2;
            background: #f2fbf5;
        }

        .warning {
            border-color: <?php echo $sand; ?>;
            background: #fff8ea;
        }

        .alert {
            border-color: #efc7c7;
            background: #fff5f5;
        }

        .meta-table {
            border-collapse: collapse;
            width: 100%;
        }

        .meta-table td {
            border-bottom: 1px solid #eee5d6;
            color: <?php echo $navy; ?>;
            font-size: 14px;
            padding: 11px 0;
            vertical-align: top;
        }

        .meta-table tr:last-child td {
            border-bottom: 0;
        }

        .meta-label {
            color: <?php echo $muted; ?>;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.06em;
            padding-right: 16px;
            text-transform: uppercase;
            width: 38%;
        }

        .meta-value {
            font-weight: 600;
            text-align: left;
        }

        .button {
            background: <?php echo $red; ?>;
            border-radius: 999px;
            color: <?php echo $white; ?> !important;
            display: inline-block;
            font-size: 14px;
            font-weight: 700;
            margin: 8px 6px 0 0;
            padding: 13px 22px;
            text-align: center;
            text-decoration: none;
        }

        .button-secondary {
            background: <?php echo $navy; ?>;
        }

        .email-footer {
            background: #f2eadc;
            border-top: 1px solid <?php echo $sand; ?>;
            color: <?php echo $muted; ?>;
            font-size: 12px;
            line-height: 1.6;
            padding: 24px 22px;
            text-align: center;
        }

        .email-footer strong {
            color: <?php echo $navy; ?>;
        }

        .email-footer a {
            color: <?php echo $red; ?> !important;
        }

        @media only screen and (max-width: 480px) {
            .email-outer {
                padding: 12px 8px !important;
            }

            .email-header {
                padding: 24px 18px !important;
            }

            .email-header h1 {
                font-size: 21px !important;
            }

            .email-content {
                padding: 22px 16px !important;
            }

            .email-card,
            .tour-details,
            .info-box,
            .warning,
            .success,
            .alert {
                padding: 16px !important;
            }

            .meta-table,
            .meta-table tbody,
            .meta-table tr,
            .meta-table td {
                display: block !important;
                width: 100% !important;
            }

            .meta-label {
                border-bottom: 0 !important;
                padding-bottom: 0 !important;
                padding-right: 0 !important;
            }

            .meta-value {
                padding-top: 2px !important;
            }

            .button {
                box-sizing: border-box;
                display: block !important;
                margin: 10px 0 0 !important;
                width: 100% !important;
            }
        }
    </style>
    <?php do_action('mrhba_email_styles'); ?>
</head>
<body>
    <div class="email-outer">
        <div class="email-container">
            <div class="email-header">
                <?php if ($logo_url): ?>
                    <img class="logo" src="<?php echo esc_url($logo_url); ?>" alt="<?php echo esc_attr($brand_name); ?>" width="96" height="96">
                <?php endif; ?>
                <h1><?php echo esc_html($subject); ?></h1>
                <p><?php echo esc_html($tagline); ?></p>
            </div>

            <div class="email-content">
                <?php echo $content; ?>
            </div>

            <div class="email-footer">
                <p><strong><?php echo esc_html($brand_name); ?></strong><br>
                <?php esc_html_e('Marrakech, Morocco', 'mrhbazhni-booking'); ?></p>
                <p><?php echo esc_html($contact_phone); ?><br>
                <a href="mailto:<?php echo esc_attr($contact_email); ?>"><?php echo esc_html($contact_email); ?></a></p>
                <p><small><?php echo esc_html($footer_booking_context); ?></small></p>
                <p><small>&copy; <?php echo date('Y'); ?> <?php echo esc_html($brand_name); ?>. <?php esc_html_e('All rights reserved.', 'mrhbazhni-booking'); ?></small></p>
            </div>
        </div>
    </div>
</body>
</html>
