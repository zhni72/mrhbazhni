<?php
/**
 * Organized Departure Team notification content.
 *
 * One dynamic template for:
 * - assigned
 * - confirmed
 * - completed
 * - cancelled
 *
 * Wrapped by email-template-base-organized.php.
 *
 * Expected variables:
 * @var string $recipient_name
 * @var string $event_type
 * @var string $assignment_role
 * @var int    $assignment_id
 * @var int    $departure_id
 * @var string $departure_date
 * @var string $service_start_date
 * @var string $service_end_date
 * @var string $service_start_time
 * @var string $service_end_time
 * @var string $tour_name
 */

$recipient_name = trim(
    isset($recipient_name)
        ? (string) $recipient_name
        : ''
);

if ($recipient_name === '') {
    $recipient_name = __('Team member', 'mrhbazhni-booking');
}

$event_type = strtolower(
    trim(
        isset($event_type)
            ? (string) $event_type
            : ''
    )
);

$assignment_role = strtolower(
    trim(
        isset($assignment_role)
            ? (string) $assignment_role
            : ''
    )
);

$assignment_id = isset($assignment_id)
    ? (int) $assignment_id
    : 0;

$departure_id = isset($departure_id)
    ? (int) $departure_id
    : 0;

$departure_date = trim(
    isset($departure_date)
        ? (string) $departure_date
        : ''
);

$service_start_date = trim(
    isset($service_start_date)
        ? (string) $service_start_date
        : ''
);

$service_end_date = trim(
    isset($service_end_date)
        ? (string) $service_end_date
        : ''
);

$service_start_time = trim(
    isset($service_start_time)
        ? (string) $service_start_time
        : ''
);

$service_end_time = trim(
    isset($service_end_time)
        ? (string) $service_end_time
        : ''
);

$tour_name = trim(
    isset($tour_name)
        ? (string) $tour_name
        : ''
);

if ($tour_name === '') {
    $tour_name = $departure_id > 0
        ? sprintf(
            __('Organized trip #%d', 'mrhbazhni-booking'),
            $departure_id
        )
        : __('Organized trip', 'mrhbazhni-booking');
}

$role_labels = [
    'trip_leader' =>
        __('Trip leader', 'mrhbazhni-booking'),
    'certified_guide' =>
        __('Certified guide', 'mrhbazhni-booking'),
    'driver' =>
        __('Driver', 'mrhbazhni-booking'),
    'driver_guide' =>
        __('Driver-guide', 'mrhbazhni-booking'),
];

$role_label = $role_labels[$assignment_role]
    ?? __('Operations team member', 'mrhbazhni-booking');

$event_config = [
    'assigned' => [
        'kicker' =>
            __('New assignment', 'mrhbazhni-booking'),
        'title' =>
            __('You have been assigned to an organized trip.', 'mrhbazhni-booking'),
        'message' =>
            __('Please review the operational details below and contact the operations team if any information requires clarification.', 'mrhbazhni-booking'),
        'box_class' => 'info-box',
    ],

    'confirmed' => [
        'kicker' =>
            __('Assignment confirmed', 'mrhbazhni-booking'),
        'title' =>
            __('Your organized trip assignment is confirmed.', 'mrhbazhni-booking'),
        'message' =>
            __('Your assignment is now confirmed. Please keep the operational details below available for the trip.', 'mrhbazhni-booking'),
        'box_class' => 'success',
    ],

    'completed' => [
        'kicker' =>
            __('Assignment completed', 'mrhbazhni-booking'),
        'title' =>
            __('Your organized trip assignment has been completed.', 'mrhbazhni-booking'),
        'message' =>
            __('Thank you for your contribution to this Mrhbazhni organized trip.', 'mrhbazhni-booking'),
        'box_class' => 'success',
    ],

    'cancelled' => [
        'kicker' =>
            __('Assignment cancelled', 'mrhbazhni-booking'),
        'title' =>
            __('Your organized trip assignment has been cancelled.', 'mrhbazhni-booking'),
        'message' =>
            __('Please disregard the previous assignment instructions unless the operations team contacts you with an updated arrangement.', 'mrhbazhni-booking'),
        'box_class' => 'alert',
    ],
];

$config = $event_config[$event_type]
    ?? [
        'kicker' =>
            __('Assignment update', 'mrhbazhni-booking'),
        'title' =>
            __('Your organized trip assignment has been updated.', 'mrhbazhni-booking'),
        'message' =>
            __('Please review the operational information below.', 'mrhbazhni-booking'),
        'box_class' => 'info-box',
    ];

$service_date_text = '';

if (
    $service_start_date !== ''
    && $service_end_date !== ''
) {
    $service_date_text =
        $service_start_date === $service_end_date
            ? $service_start_date
            : $service_start_date
                . ' → '
                . $service_end_date;
} elseif ($service_start_date !== '') {
    $service_date_text = $service_start_date;
} elseif ($service_end_date !== '') {
    $service_date_text = $service_end_date;
}

$service_time_text = '';

if (
    $service_start_time !== ''
    && $service_end_time !== ''
) {
    $service_time_text =
        $service_start_time
        . ' → '
        . $service_end_time;
} elseif ($service_start_time !== '') {
    $service_time_text = $service_start_time;
} elseif ($service_end_time !== '') {
    $service_time_text = $service_end_time;
}

$contact_email = apply_filters(
    'mrhba_contact_email',
    'contact@mrhbazhni.com'
);
?>

<p class="email-kicker">
    <?php echo esc_html($config['kicker']); ?>
</p>

<h2>
    <?php
    printf(
        esc_html__('Hello %s,', 'mrhbazhni-booking'),
        esc_html($recipient_name)
    );
    ?>
</h2>

<p>
    <?php echo esc_html($config['title']); ?>
</p>

<div class="<?php echo esc_attr($config['box_class']); ?>">
    <p>
        <?php echo esc_html($config['message']); ?>
    </p>
</div>

<div class="tour-details">
    <h3>
        <?php
        esc_html_e(
            'Operational assignment details',
            'mrhbazhni-booking'
        );
        ?>
    </h3>

    <table
        class="meta-table"
        role="presentation"
        cellspacing="0"
        cellpadding="0"
    >
        <tr>
            <td class="meta-label">
                <?php
                esc_html_e(
                    'Trip',
                    'mrhbazhni-booking'
                );
                ?>
            </td>
            <td class="meta-value">
                <?php echo esc_html($tour_name); ?>
            </td>
        </tr>

        <?php if ($departure_id > 0): ?>
            <tr>
                <td class="meta-label">
                    <?php
                    esc_html_e(
                        'Departure ID',
                        'mrhbazhni-booking'
                    );
                    ?>
                </td>
                <td class="meta-value">
                    #<?php echo esc_html($departure_id); ?>
                </td>
            </tr>
        <?php endif; ?>

        <?php if ($assignment_id > 0): ?>
            <tr>
                <td class="meta-label">
                    <?php
                    esc_html_e(
                        'Assignment ID',
                        'mrhbazhni-booking'
                    );
                    ?>
                </td>
                <td class="meta-value">
                    #<?php echo esc_html($assignment_id); ?>
                </td>
            </tr>
        <?php endif; ?>

        <tr>
            <td class="meta-label">
                <?php
                esc_html_e(
                    'Role',
                    'mrhbazhni-booking'
                );
                ?>
            </td>
            <td class="meta-value">
                <?php echo esc_html($role_label); ?>
            </td>
        </tr>

        <?php if ($departure_date !== ''): ?>
            <tr>
                <td class="meta-label">
                    <?php
                    esc_html_e(
                        'Departure date',
                        'mrhbazhni-booking'
                    );
                    ?>
                </td>
                <td class="meta-value">
                    <?php echo esc_html($departure_date); ?>
                </td>
            </tr>
        <?php endif; ?>

        <?php if ($service_date_text !== ''): ?>
            <tr>
                <td class="meta-label">
                    <?php
                    esc_html_e(
                        'Service dates',
                        'mrhbazhni-booking'
                    );
                    ?>
                </td>
                <td class="meta-value">
                    <?php echo esc_html($service_date_text); ?>
                </td>
            </tr>
        <?php endif; ?>

        <?php if ($service_time_text !== ''): ?>
            <tr>
                <td class="meta-label">
                    <?php
                    esc_html_e(
                        'Service time',
                        'mrhbazhni-booking'
                    );
                    ?>
                </td>
                <td class="meta-value">
                    <?php echo esc_html($service_time_text); ?>
                </td>
            </tr>
        <?php endif; ?>
    </table>
</div>

<div class="info-box">
    <h4>
        <?php
        esc_html_e(
            'Operations contact',
            'mrhbazhni-booking'
        );
        ?>
    </h4>

    <p>
        <?php
        esc_html_e(
            'If you have any timing, logistics, route, availability, or operational question, contact the Mrhbazhni operations team.',
            'mrhbazhni-booking'
        );
        ?>
    </p>

    <p>
        <a
            href="mailto:<?php echo esc_attr($contact_email); ?>"
            class="button"
        >
            <?php
            esc_html_e(
                'Contact operations',
                'mrhbazhni-booking'
            );
            ?>
        </a>
    </p>
</div>

<p>
    <?php
    esc_html_e(
        'Best regards,',
        'mrhbazhni-booking'
    );
    ?>
    <br>
    <strong>
        <?php
        esc_html_e(
            'The Mrhbazhni Team',
            'mrhbazhni-booking'
        );
        ?>
    </strong>
</p>
