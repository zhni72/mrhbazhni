<?php
/**
 * Notifications list view for admin dashboard
 * 
 * @package MRHBAZHNI_BOOKING
 * @version 2.0.0
 * 
 * Available variables:
 * @var array $notifications List of notification objects
 * @var int   $total         Total notifications count
 * @var int   $per_page      Items per page
 * @var int   $current_page  Current page number
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Get current page parameters
$current_page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
$status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
$type_filter = isset($_GET['type']) ? sanitize_text_field($_GET['type']) : '';

// Prepare filter URL
$filter_url = remove_query_arg(['paged', 'status', 'type']);
?>

<div class="wrap">
    <h1 class="wp-heading-inline">
        <span class="dashicons dashicons-email"></span>
        <?php _e('📧 Notifications Log', 'mrhbazhni-booking'); ?>
    </h1>
    
    <a href="<?php echo esc_url(admin_url('admin-post.php?action=mrhba_retry_failed_notifications')); ?>" 
       class="page-title-action" 
       style="background: #dc3545; color: white;">
        <?php _e('Retry Failed', 'mrhbazhni-booking'); ?>
    </a>
    
    <hr class="wp-header-end">

    <!-- Filters -->
    <div class="tablenav top">
        <div class="alignleft actions">
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="city-tours-notifications">
                
                <select name="type">
                    <option value=""><?php _e('All Types', 'mrhbazhni-booking'); ?></option>
                    <option value="client_confirmation" <?php selected($type_filter, 'client_confirmation'); ?>>
                        <?php _e('Client Confirmation', 'mrhbazhni-booking'); ?>
                    </option>
                    <option value="guide_assignment" <?php selected($type_filter, 'guide_assignment'); ?>>
                        <?php _e('Guide Assignment', 'mrhbazhni-booking'); ?>
                    </option>
                    <option value="admin_alert" <?php selected($type_filter, 'admin_alert'); ?>>
                        <?php _e('Admin Alert', 'mrhbazhni-booking'); ?>
                    </option>
                    <option value="payment_confirmation" <?php selected($type_filter, 'payment_confirmation'); ?>>
                        <?php _e('Payment Confirmation', 'mrhbazhni-booking'); ?>
                    </option>
                </select>
                
                <select name="status">
                    <option value=""><?php _e('All Status', 'mrhbazhni-booking'); ?></option>
                    <option value="sent" <?php selected($status_filter, 'sent'); ?>>
                        <?php _e('✅ Sent', 'mrhbazhni-booking'); ?>
                    </option>
                    <option value="failed" <?php selected($status_filter, 'failed'); ?>>
                        <?php _e('❌ Failed', 'mrhbazhni-booking'); ?>
                    </option>
                    <option value="pending" <?php selected($status_filter, 'pending'); ?>>
                        <?php _e('⏳ Pending', 'mrhbazhni-booking'); ?>
                    </option>
                </select>
                
                <input type="submit" class="button" value="<?php esc_attr_e('Filter', 'mrhbazhni-booking'); ?>">
                <a href="<?php echo esc_url(remove_query_arg(['type', 'status', 'paged'])); ?>" class="button">
                    <?php _e('Reset', 'mrhbazhni-booking'); ?>
                </a>
            </form>
        </div>
        
        <div class="tablenav-pages">
            <span class="displaying-num">
                <?php printf(__('%d items', 'mrhbazhni-booking'), $total); ?>
            </span>
        </div>
    </div>

    <!-- Notifications Table -->
    <table class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th scope="col" class="manage-column" width="50">
                    <span><?php _e('ID', 'mrhbazhni-booking'); ?></span>
                </th>
                <th scope="col" class="manage-column" width="150">
                    <span><?php _e('Type', 'mrhbazhni-booking'); ?></span>
                </th>
                <th scope="col" class="manage-column" width="200">
                    <span><?php _e('Recipient', 'mrhbazhni-booking'); ?></span>
                </th>
                <th scope="col" class="manage-column">
                    <span><?php _e('Subject', 'mrhbazhni-booking'); ?></span>
                </th>
                <th scope="col" class="manage-column" width="100">
                    <span><?php _e('Status', 'mrhbazhni-booking'); ?></span>
                </th>
                <th scope="col" class="manage-column" width="150">
                    <span><?php _e('Date', 'mrhbazhni-booking'); ?></span>
                </th>
                <th scope="col" class="manage-column" width="80">
                    <span><?php _e('Actions', 'mrhbazhni-booking'); ?></span>
                </th>
             </tr>
        </thead>
        <tbody>
            <?php if (empty($notifications)): ?>
                <tr>
                    <td colspan="7" style="text-align: center;">
                        <?php _e('No notifications found.', 'mrhbazhni-booking'); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($notifications as $notif): ?>
                    <?php
                    // Status badge
                    $status_class = '';
                    $status_icon = '';
                    switch ($notif->email_status) {
                        case 'sent':
                            $status_class = 'status-sent';
                            $status_icon = '✅';
                            $status_text = __('Sent', 'mrhbazhni-booking');
                            break;
                        case 'failed':
                            $status_class = 'status-failed';
                            $status_icon = '❌';
                            $status_text = __('Failed', 'mrhbazhni-booking');
                            break;
                        default:
                            $status_class = 'status-pending';
                            $status_icon = '⏳';
                            $status_text = __('Pending', 'mrhbazhni-booking');
                    }
                    
                    // Type badge
                    $type_label = '';
                    switch ($notif->notification_type) {
                        case 'client_confirmation':
                            $type_label = __('Client Confirmation', 'mrhbazhni-booking');
                            break;
                        case 'guide_assignment':
                            $type_label = __('Guide Assignment', 'mrhbazhni-booking');
                            break;
                        case 'admin_alert':
                            $type_label = __('Admin Alert', 'mrhbazhni-booking');
                            break;
                        case 'payment_confirmation':
                            $type_label = __('Payment Confirmation', 'mrhbazhni-booking');
                            break;
                        default:
                            $type_label = ucfirst(str_replace('_', ' ', $notif->notification_type));
                    }
                    ?>
                    <tr>
                        <td>#<?php echo esc_html($notif->notification_id); ?></td>
                        <td>
                            <span class="notification-type">
                                <?php echo esc_html($type_label); ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($notif->recipient_type === 'client'): ?>
                                <span class="dashicons dashicons-businessperson"></span>
                            <?php elseif ($notif->recipient_type === 'guide'): ?>
                                <span class="dashicons dashicons-groups"></span>
                            <?php else: ?>
                                <span class="dashicons dashicons-admin-users"></span>
                            <?php endif; ?>
                            <?php echo esc_html($notif->recipient_name ?: $notif->recipient_email); ?>
                            <br>
                            <small><?php echo esc_html($notif->recipient_email); ?></small>
                        </td>
                        <td>
                            <strong><?php echo esc_html($notif->email_subject); ?></strong>
                        </td>
                        <td class="<?php echo esc_attr($status_class); ?>">
                            <?php echo $status_icon; ?> <?php echo esc_html($status_text); ?>
                            <?php if ($notif->error_message): ?>
                                <br>
                                <small class="error-msg" style="color: #dc3545;">
                                    <?php echo esc_html(substr($notif->error_message, 0, 50)); ?>
                                </small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php echo date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($notif->created_at)); ?>
                        </td>
                        <td>
                            <button type="button" 
                                    class="button button-small view-notification" 
                                    data-id="<?php echo esc_attr($notif->notification_id); ?>"
                                    title="<?php esc_attr_e('View Details', 'mrhbazhni-booking'); ?>">
                                <span class="dashicons dashicons-visibility"></span>
                            </button>
                            
                            <?php if ($notif->email_status === 'failed'): ?>
                                <button type="button" 
                                        class="button button-small retry-notification" 
                                        data-id="<?php echo esc_attr($notif->notification_id); ?>"
                                        title="<?php esc_attr_e('Retry', 'mrhbazhni-booking'); ?>">
                                    <span class="dashicons dashicons-update"></span>
                                </button>
                            <?php endif; ?>
                            
                            <button type="button" 
                                    class="button button-small delete-notification" 
                                    data-id="<?php echo esc_attr($notif->notification_id); ?>"
                                    title="<?php esc_attr_e('Delete', 'mrhbazhni-booking'); ?>">
                                <span class="dashicons dashicons-trash"></span>
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr>
                <th><?php _e('ID', 'mrhbazhni-booking'); ?></th>
                <th><?php _e('Type', 'mrhbazhni-booking'); ?></th>
                <th><?php _e('Recipient', 'mrhbazhni-booking'); ?></th>
                <th><?php _e('Subject', 'mrhbazhni-booking'); ?></th>
                <th><?php _e('Status', 'mrhbazhni-booking'); ?></th>
                <th><?php _e('Date', 'mrhbazhni-booking'); ?></th>
                <th><?php _e('Actions', 'mrhbazhni-booking'); ?></th>
            </tr>
        </tfoot>
    </table>

    <!-- Pagination -->
    <?php if ($total > $per_page): ?>
        <div class="tablenav bottom">
            <div class="tablenav-pages">
                <?php
                echo paginate_links([
                    'base' => add_query_arg('paged', '%#%'),
                    'format' => '',
                    'prev_text' => '&laquo;',
                    'next_text' => '&raquo;',
                    'total' => ceil($total / $per_page),
                    'current' => $current_page
                ]);
                ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Modal for notification details -->
<div id="notification-details-modal" style="display: none;">
    <div class="modal-content">
        <div class="modal-header">
            <h3><?php _e('Notification Details', 'mrhbazhni-booking'); ?></h3>
            <span class="modal-close">&times;</span>
        </div>
        <div class="modal-body">
            <pre id="notification-details-content"></pre>
        </div>
    </div>
</div>

<style>
    .status-sent { color: #28a745; font-weight: bold; }
    .status-failed { color: #dc3545; font-weight: bold; }
    .status-pending { color: #ffc107; font-weight: bold; }
    
    .notification-type {
        display: inline-block;
        padding: 3px 8px;
        background: #f0f0f1;
        border-radius: 3px;
        font-size: 11px;
    }
    
    .error-msg {
        display: block;
        font-size: 10px;
        margin-top: 3px;
    }
    
    /* Modal styles */
    #notification-details-modal {
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0,0,0,0.5);
        z-index: 10000;
    }
    
    .modal-content {
        position: relative;
        background: #fff;
        margin: 10% auto;
        padding: 0;
        width: 60%;
        max-width: 800px;
        border-radius: 5px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.3);
    }
    
    .modal-header {
        padding: 15px 20px;
        background: #2B2D42;
        color: white;
        border-radius: 5px 5px 0 0;
    }
    
    .modal-body {
        padding: 20px;
        max-height: 500px;
        overflow: auto;
    }
    
    .modal-close {
        float: right;
        font-size: 28px;
        font-weight: bold;
        cursor: pointer;
    }
    
    .modal-close:hover {
        color: #EF233C;
    }
</style>

<script>
jQuery(document).ready(function($) {
    // View notification details
    $('.view-notification').on('click', function() {
        var id = $(this).data('id');
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mrhba_get_notification_details',
                notification_id: id,
                nonce: '<?php echo wp_create_nonce('mrhba_notification_nonce'); ?>'
            },
            success: function(response) {
                if (response.success) {
                    $('#notification-details-content').text(JSON.stringify(response.data, null, 2));
                    $('#notification-details-modal').show();
                } else {
                    alert(response.data.message);
                }
            }
        });
    });
    
    // Retry failed notification
    $('.retry-notification').on('click', function() {
        var id = $(this).data('id');
        
        if (confirm('<?php _e('Retry sending this notification?', 'mrhbazhni-booking'); ?>')) {
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'mrhba_retry_notification',
                    notification_id: id,
                    nonce: '<?php echo wp_create_nonce('mrhba_notification_nonce'); ?>'
                },
                success: function(response) {
                    if (response.success) {
                        location.reload();
                    } else {
                        alert(response.data.message);
                    }
                }
            });
        }
    });
    
    // Delete notification
    $('.delete-notification').on('click', function() {
        var id = $(this).data('id');
        
        if (confirm('<?php _e('Delete this notification?', 'mrhbazhni-booking'); ?>')) {
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'mrhba_delete_notification',
                    notification_id: id,
                    nonce: '<?php echo wp_create_nonce('mrhba_notification_nonce'); ?>'
                },
                success: function(response) {
                    if (response.success) {
                        location.reload();
                    } else {
                        alert(response.data.message);
                    }
                }
            });
        }
    });
    
    // Close modal
    $('.modal-close, #notification-details-modal').on('click', function(e) {
        if (e.target === this) {
            $('#notification-details-modal').hide();
        }
    });
});
</script>