<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$queue_count = (int) ( $queue_overview['count'] ?? 0 );
$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
$settings_messages = get_settings_errors();
$settings_saved = ! empty( $_GET['settings-updated'] ) && ! empty( $settings_messages ) &&
    ! array_filter( $settings_messages, static fn( $notice ) => ! in_array( $notice['type'], [ 'success', 'updated' ], true ) ) &&
    in_array( 'settings_updated', array_column( $settings_messages, 'code' ), true );
$plugin_data = get_file_data( dirname( __DIR__ ) . '/tgnotify.php', [ 'version' => 'Version' ] );
$parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
$wc_active = function_exists( 'wc_get_order' );
$cf7_active = class_exists( 'WPCF7_ContactForm' ) && post_type_exists( 'wpcf7_contact_form' );
$wc_state = $this->integration_state( $wc_active, 'woocommerce/woocommerce.php', 'woocommerce' );
$cf7_state = $this->integration_state( $cf7_active, 'contact-form-7/wp-contact-form-7.php', 'contact-form-7' );
$diagnostic_warning = ! empty( $queue_overview['blocked_token'] ) || ! empty( $queue_overview['capacity_warning'] ) ||
    ! empty( $queue_overview['repeated_failure_warning'] ) || ! empty( $queue_overview['error'] );
?>
<div class="wrap tgnotify-admin">
    <header class="tgnotify-header">
        <div class="tgnotify-spread"><h1><?php esc_html_e( 'c0dx: TGNotify', 'tgnotify' ); ?></h1><span class="description" title="<?php echo esc_attr( sprintf( __( 'Installed version: %s', 'tgnotify' ), $plugin_data['version'] ) ); ?>">v<?php echo esc_html( $plugin_data['version'] ); ?></span></div>
        <p class="description"><?php esc_html_e( 'WooCommerce and Contact Form 7 notifications in Telegram', 'tgnotify' ); ?></p>
        <div class="tgnotify-spread">
            <div><?php if ( $about_content ) : ?><button type="button" class="button" data-tgnotify-open="tgnotify-about-modal" aria-haspopup="dialog" aria-controls="tgnotify-about-modal"><?php esc_html_e( 'Description and examples', 'tgnotify' ); ?></button><?php endif; ?></div>
            <div class="tgnotify-actions"><a href="https://github.com/c0dx-dev/tgnotify" target="_blank" rel="noopener noreferrer">GitHub</a><span aria-hidden="true">·</span><a href="https://c0dx.ru/" target="_blank" rel="noopener noreferrer">c0dx.ru</a></div>
        </div>
    </header>
    <?php $this->render_action_notices( $settings_messages ); ?>
    <div class="tgnotify-grid tgnotify-status-grid">
        <section class="card tgnotify-card" aria-labelledby="tgnotify-delivery-title">
            <h2 id="tgnotify-delivery-title"><?php esc_html_e( 'Delivery status', 'tgnotify' ); ?></h2>
            <?php if ( isset( $queue_overview['error'] ) ) : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html( $queue_overview['error'] ); ?></p></div>
            <?php else : ?>
                <p class="tgnotify-state tgnotify-state--<?php echo $diagnostic_warning ? 'warning' : ( $queue_count ? 'neutral' : 'success' ); ?>"><span class="dashicons <?php echo $diagnostic_warning ? 'dashicons-warning' : ( $queue_count ? 'dashicons-clock' : 'dashicons-yes-alt' ); ?>" aria-hidden="true"></span>
                <strong><?php echo esc_html( $queue_count ? sprintf( __( 'Notifications awaiting delivery: %d.', 'tgnotify' ), $queue_count ) : __( 'The message queue is empty.', 'tgnotify' ) ); ?></strong></p>
                <div class="tgnotify-facts">
                    <div class="tgnotify-queue-fact"><p class="description"><?php esc_html_e( 'Waiting for delivery', 'tgnotify' ); ?></p><strong class="tgnotify-queue-number"><?php echo esc_html( (string) $queue_count ); ?></strong></div>
                    <div class="tgnotify-delivery-times">
                        <p class="description"><?php esc_html_e( 'Last confirmed successful delivery', 'tgnotify' ); ?></p>
                        <p class="tgnotify-fact-value"><?php echo esc_html( ! empty( $queue_overview['last_success'] ) ? wp_date( $date_format, $queue_overview['last_success'] ) : __( 'No data', 'tgnotify' ) ); ?></p>
                        <p class="description"><?php esc_html_e( 'Next delivery attempt', 'tgnotify' ); ?></p>
                        <p class="tgnotify-fact-value"><?php echo esc_html( ! empty( $queue_overview['earliest_attempt'] ) ? wp_date( $date_format, $queue_overview['earliest_attempt'] ) : __( 'Not scheduled', 'tgnotify' ) ); ?></p>
                    </div>
                </div>
                <?php if ( ! empty( $queue_overview['capacity_warning'] ) ) : ?><div class="notice notice-warning inline"><p><?php esc_html_e( 'Delivery queue is nearing capacity.', 'tgnotify' ); ?></p></div><?php endif; ?>
                <?php if ( ! empty( $queue_overview['blocked_token'] ) ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html( sprintf( __( '%d notifications paused because the bot token changed.', 'tgnotify' ), $queue_overview['blocked_token'] ) ); ?></p></div><?php endif; ?>
                <?php if ( ! empty( $queue_overview['repeated_failure_warning'] ) ) : ?><div class="notice notice-warning inline"><p><?php esc_html_e( 'Repeated delivery failures have been observed over at least ten minutes.', 'tgnotify' ); ?></p></div><?php endif; ?>
            <?php endif; ?>
            <?php if ( $last_error ) : ?><div class="notice notice-warning inline"><p><?php echo esc_html( wp_date( $date_format, $last_error['at'] ) . ' — ' . $last_error['message'] ); ?></p></div><?php endif; ?>
            <div class="tgnotify-card-bottom"><button type="button" class="button" data-tgnotify-open="tgnotify-diagnostics-modal" aria-haspopup="dialog" aria-controls="tgnotify-diagnostics-modal"><?php esc_html_e( 'Details', 'tgnotify' ); ?></button></div>
        </section>
        <?php C0DX_TGNotify_Updater::render_status(); ?>
    </div>
    <form id="tgnotify-settings" method="post" action="options.php">
        <?php settings_fields( $this->settings_group ); ?>
        <div class="tgnotify-grid">
            <section class="card tgnotify-card">
                <h2><?php esc_html_e( 'Notification sources', 'tgnotify' ); ?></h2>
                <div data-tgnotify-source="wc">
                    <div class="tgnotify-spread"><h3>WooCommerce</h3><?php $this->render_integration_state( $wc_state ); ?></div>
                    <?php $this->render_notification_state( 'wc', $wc_active ); $this->render_enable_wc_field( $wc_active ); $this->render_enable_wc_status_field( $wc_active ); ?>
                </div>
                <hr />
                <div data-tgnotify-source="cf7">
                    <div class="tgnotify-spread"><h3>Contact Form 7</h3><?php $this->render_integration_state( $cf7_state ); ?></div>
                    <?php $this->render_notification_state( 'cf7', $cf7_active ); $this->render_enable_cf7_field( $cf7_active ); ?>
                </div>
            </section>
            <section class="card tgnotify-card">
                <h2><?php esc_html_e( 'Telegram connection', 'tgnotify' ); ?></h2>
                <label for="tgnotify-bot-token"><strong><?php esc_html_e( 'Bot Token', 'tgnotify' ); ?></strong></label>
                <?php $this->render_bot_token_field(); ?>
            </section>
        </div>
        <section class="card tgnotify-card">
            <h2><?php esc_html_e( 'Notification recipients', 'tgnotify' ); ?></h2>
            <p class="description"><?php esc_html_e( 'Assignments apply to enabled automatic notification sources.', 'tgnotify' ); ?></p>
            <?php $this->render_chat_ids_field(); ?>
        </section>
        <section class="card tgnotify-card">
            <h2><?php esc_html_e( 'Delivery settings', 'tgnotify' ); ?></h2>
            <div class="tgnotify-grid tgnotify-settings-grid"><div>
                <label for="tgnotify-parse-mode"><strong><?php esc_html_e( 'Message formatting', 'tgnotify' ); ?></strong></label>
                <?php $this->render_parse_mode_field(); ?>
                <p class="description"><?php esc_html_e( 'Change of format does not convert saved custom templates.', 'tgnotify' ); ?></p>
                <?php if ( $about_content ) : ?><button type="button" class="button-link" data-tgnotify-open="tgnotify-about-modal" aria-haspopup="dialog" aria-controls="tgnotify-about-modal"><?php esc_html_e( 'Description and examples', 'tgnotify' ); ?></button><?php endif; ?>
            </div><div><h3><?php esc_html_e( 'Delivery mode', 'tgnotify' ); ?></h3><?php $this->render_send_async_field(); ?></div></div>
        </section>
        <section class="card tgnotify-card">
            <div class="tgnotify-spread"><h2>WooCommerce</h2><?php $this->render_notification_state( 'wc', $wc_active, true ); ?></div>
            <div class="tgnotify-editor-grid"><div>
    <div class="tgnotify-spread"><label for="tgnotify-order-template"><strong><?php esc_html_e( 'Message template', 'tgnotify' ); ?></strong></label><div class="tgnotify-actions"><span class="description" data-tgnotify-template-kind="tgnotify-order-template" data-default-label="<?php esc_attr_e( 'Default template', 'tgnotify' ); ?>" data-custom-label="<?php esc_attr_e( 'Custom template', 'tgnotify' ); ?>" hidden></span><span class="description tgnotify-format-label"><?php echo esc_html( $parse_mode ); ?></span></div></div>
    <?php $this->render_order_template_field(); ?>
    <div class="tgnotify-spread"><span class="description"><?php esc_html_e( 'Template characters:', 'tgnotify' ); ?> <span data-tgnotify-count="tgnotify-order-template">0</span></span><span class="description" title="<?php esc_attr_e( 'Telegram allows 4096 characters after formatting. If the limit is exceeded, the notification is not sent. Messages are not truncated or split.', 'tgnotify' ); ?>"><?php esc_html_e( 'Telegram limit: 4096 characters', 'tgnotify' ); ?></span></div>
    <p class="description"><?php esc_html_e( 'Leave a template empty to use the default for the selected format. Existing custom templates are not converted when the format changes.', 'tgnotify' ); ?></p>
    <button type="button" class="button" data-tgnotify-reset="tgnotify-order-template"><?php esc_html_e( 'Restore default template', 'tgnotify' ); ?></button>
</div><aside><h3><?php esc_html_e( 'Available placeholders', 'tgnotify' ); ?></h3><div class="tgnotify-tags"><button type="button" class="button button-small tgnotify-copy-tag" data-tag="{order_id}" title="<?php esc_attr_e( 'Order ID', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Order ID', 'tgnotify' ); ?>: {order_id}"><code>{order_id}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{event_title}" title="<?php esc_attr_e( 'Event title', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Event title', 'tgnotify' ); ?>: {event_title}"><code>{event_title}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{status}" title="<?php esc_attr_e( 'Localized order status', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Localized order status', 'tgnotify' ); ?>: {status}"><code>{status}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{customer_note}" title="<?php esc_attr_e( 'Customer note', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Customer note', 'tgnotify' ); ?>: {customer_note}"><code>{customer_note}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{from_status}" title="<?php esc_attr_e( 'Previous status code', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Previous status code', 'tgnotify' ); ?>: {from_status}"><code>{from_status}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{to_status}" title="<?php esc_attr_e( 'New status code', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'New status code', 'tgnotify' ); ?>: {to_status}"><code>{to_status}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{customer_name}" title="<?php esc_attr_e( 'Customer name', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Customer name', 'tgnotify' ); ?>: {customer_name}"><code>{customer_name}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{phone}" title="<?php esc_attr_e( 'Customer phone', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Customer phone', 'tgnotify' ); ?>: {phone}"><code>{phone}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{email}" title="<?php esc_attr_e( 'Customer email', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Customer email', 'tgnotify' ); ?>: {email}"><code>{email}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{total}" title="<?php esc_attr_e( 'Order total', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Order total', 'tgnotify' ); ?>: {total}"><code>{total}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{items}" title="<?php esc_attr_e( 'Order items', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Order items', 'tgnotify' ); ?>: {items}"><code>{items}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{order_link}" title="<?php esc_attr_e( 'Order link', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Order link', 'tgnotify' ); ?>: {order_link}"><code>{order_link}</code></button></div><p class="description"><?php esc_html_e( 'Copy a placeholder by clicking it.', 'tgnotify' ); ?></p><p class="description tgnotify-copy-feedback" role="status"></p></aside></div>
<hr />
<div class="tgnotify-actions"><button type="submit" class="button" form="tgnotify-test-order"><?php esc_html_e( 'Send a test order', 'tgnotify' ); ?></button><span class="description"><?php esc_html_e( 'Send sample order data using the current template.', 'tgnotify' ); ?></span></div>
        </section>
        <section class="card tgnotify-card">
            <div class="tgnotify-spread"><h2>Contact Form 7</h2><?php $this->render_notification_state( 'cf7', $cf7_active, true ); ?></div>
            <h3><?php esc_html_e( 'Select CF7 forms for notifications', 'tgnotify' ); ?></h3>
            <?php $this->render_cf7_forms_field(); ?>
            <hr />
            <div class="tgnotify-editor-grid"><div>
    <div class="tgnotify-spread"><label for="tgnotify-cf7-template"><strong><?php esc_html_e( 'Message template', 'tgnotify' ); ?></strong></label><div class="tgnotify-actions"><span class="description" data-tgnotify-template-kind="tgnotify-cf7-template" data-default-label="<?php esc_attr_e( 'Default template', 'tgnotify' ); ?>" data-custom-label="<?php esc_attr_e( 'Custom template', 'tgnotify' ); ?>" hidden></span><span class="description tgnotify-format-label"><?php echo esc_html( $parse_mode ); ?></span></div></div>
    <?php $this->render_cf7_template_field(); ?>
    <div class="tgnotify-spread"><span class="description"><?php esc_html_e( 'Template characters:', 'tgnotify' ); ?> <span data-tgnotify-count="tgnotify-cf7-template">0</span></span><span class="description" title="<?php esc_attr_e( 'Telegram allows 4096 characters after formatting. If the limit is exceeded, the notification is not sent. Messages are not truncated or split.', 'tgnotify' ); ?>"><?php esc_html_e( 'Telegram limit: 4096 characters', 'tgnotify' ); ?></span></div>
    <p class="description"><?php esc_html_e( 'Leave a template empty to use the default for the selected format. Existing custom templates are not converted when the format changes.', 'tgnotify' ); ?></p>
    <button type="button" class="button" data-tgnotify-reset="tgnotify-cf7-template"><?php esc_html_e( 'Restore default template', 'tgnotify' ); ?></button>
</div><aside><h3><?php esc_html_e( 'Available placeholders', 'tgnotify' ); ?></h3><div class="tgnotify-tags"><button type="button" class="button button-small tgnotify-copy-tag" data-tag="{form_title}" title="<?php esc_attr_e( 'Form title', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Form title', 'tgnotify' ); ?>: {form_title}"><code>{form_title}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{all_fields}" title="<?php esc_attr_e( 'All submitted fields', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'All submitted fields', 'tgnotify' ); ?>: {all_fields}"><code>{all_fields}</code></button>
<button type="button" class="button button-small tgnotify-copy-tag" data-tag="{field_{field_name}}" title="<?php esc_attr_e( 'Field by name', 'tgnotify' ); ?>" aria-label="<?php esc_attr_e( 'Field by name', 'tgnotify' ); ?>: {field_{field_name}}"><code>{field_{field_name}}</code></button></div><?php $this->render_cf7_field_picker(); ?><p class="description"><?php esc_html_e( 'Copy a placeholder by clicking it.', 'tgnotify' ); ?></p><p class="description tgnotify-copy-feedback" role="status"></p></aside></div>
<hr />
<div class="tgnotify-actions"><button type="submit" class="button" form="tgnotify-test-cf7"><?php esc_html_e( 'Send a test CF7 form', 'tgnotify' ); ?></button><span class="description"><?php esc_html_e( 'Send synthetic data for the chosen form using saved settings. No form submission or email is created.', 'tgnotify' ); ?></span></div>
        </section>
    </form>
    <section class="card tgnotify-card">
        <h2><?php esc_html_e( 'Test message', 'tgnotify' ); ?></h2>
        <form id="tgnotify-test-message" class="tgnotify-action-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'tgnotify_test', 'tgnotify_test_nonce' ); ?>
            <input type="hidden" name="action" value="tgnotify_save_test_message" />
            <div class="tgnotify-actions">
                <label for="tgnotify-test-format"><?php esc_html_e( 'Format for this test', 'tgnotify' ); ?></label>
                <select id="tgnotify-test-format" name="tgnotify_test_parse_mode">
                    <option value="HTML" <?php selected( 'MarkdownV2' !== $parse_mode ); ?>>HTML</option>
                    <option value="MarkdownV2" <?php selected( 'MarkdownV2' === $parse_mode ); ?>>MarkdownV2</option>
                </select>
            </div>
            <label for="tgnotify-test-text" class="screen-reader-text"><?php esc_html_e( 'Test message text', 'tgnotify' ); ?></label>
            <textarea id="tgnotify-test-text" name="tgnotify_test_message" rows="6" class="large-text code" required placeholder="<?php esc_attr_e( 'Test message', 'tgnotify' ); ?>"></textarea>
            <div id="tgnotify-test-controls" hidden>
                <div class="tgnotify-spread">
                    <span class="description"><?php esc_html_e( 'Source characters:', 'tgnotify' ); ?> <span id="tgnotify-test-source-count">0</span></span>
                    <span class="description"><?php esc_html_e( 'Approximate length after formatting:', 'tgnotify' ); ?> <span id="tgnotify-test-estimate" data-unknown="<?php esc_attr_e( 'Not estimated', 'tgnotify' ); ?>">0 / 4096</span></span>
                </div>
                <p id="tgnotify-test-over-limit" class="description" role="status" hidden><?php esc_html_e( 'Estimated length exceeds 4096 characters. You can send the test to check the length validation.', 'tgnotify' ); ?></p>
                <p class="description"><?php esc_html_e( 'The count is approximate. Telegram checks the final text and complex markup.', 'tgnotify' ); ?></p>
                <div class="tgnotify-actions">
                    <button type="button" class="button button-small" data-tgnotify-test-example="html"><?php esc_html_e( 'HTML example', 'tgnotify' ); ?></button>
                    <button type="button" class="button button-small" data-tgnotify-test-example="markdown"><?php esc_html_e( 'MarkdownV2 example', 'tgnotify' ); ?></button>
                    <button type="button" class="button button-small" data-tgnotify-test-example="unicode"><?php esc_html_e( 'Unicode example', 'tgnotify' ); ?></button>
                </div>
                <div class="tgnotify-actions tgnotify-test-lengths">
                    <span class="description"><?php esc_html_e( 'Fill with characters:', 'tgnotify' ); ?></span>
                    <?php foreach ( [ 4095, 4096, 4097 ] as $length ) : ?>
                    <button type="button" class="button button-small" data-tgnotify-test-length="<?php echo esc_attr( (string) $length ); ?>"><?php echo esc_html( (string) $length ); ?></button>
                    <?php endforeach; ?>
                    <button type="button" class="button button-small" data-tgnotify-test-example="clear"><?php esc_html_e( 'Clear text', 'tgnotify' ); ?></button>
                </div>
            </div>
            <p class="description"><?php esc_html_e( 'The test uses saved recipients and delivery mode. Its format does not change saved settings.', 'tgnotify' ); ?></p>
            <?php submit_button( __( 'Send test', 'tgnotify' ), 'secondary', 'submit', false ); ?>
        </form>
    </section>
    <div class="tgnotify-savebar card"><button type="submit" form="tgnotify-settings" class="button button-primary"><?php esc_html_e( 'Save settings', 'tgnotify' ); ?></button><span id="tgnotify-save-state" class="tgnotify-state tgnotify-state--<?php echo $settings_saved ? 'success' : 'neutral'; ?>" role="status" data-clean-state="<?php echo $settings_saved ? 'saved' : 'clean'; ?>" data-clean-label="<?php echo esc_attr( $settings_saved ? __( 'Settings saved.', 'default' ) : __( 'No unsaved changes', 'tgnotify' ) ); ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true" <?php echo $settings_saved ? '' : 'hidden'; ?>></span><span class="tgnotify-state-text"><?php echo esc_html( $settings_saved ? __( 'Settings saved.', 'default' ) : __( 'No unsaved changes', 'tgnotify' ) ); ?></span></span></div>
    <footer class="tgnotify-spread tgnotify-footer"><span><?php esc_html_e( 'Developed by c0dx', 'tgnotify' ); ?></span><a href="https://opensource.org/license/mit" target="_blank" rel="noopener noreferrer">MIT License</a></footer>
    <form id="tgnotify-test-order" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tgnotify-action-form">
    <?php wp_nonce_field( 'tgnotify_test_order', 'tgnotify_test_order_nonce' ); ?>
    <input type="hidden" name="action" value="tgnotify_send_test_order" />
</form>
    <form id="tgnotify-test-cf7" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tgnotify-action-form">
    <?php wp_nonce_field( 'tgnotify_test_cf7', 'tgnotify_test_cf7_nonce' ); ?>
    <input type="hidden" name="action" value="tgnotify_send_test_cf7" />
</form>
    <?php if ( $about_content ) : ?>
    <dialog id="tgnotify-about-modal" class="tgnotify-modal" aria-labelledby="tgnotify-about-modal-title">
    <div class="tgnotify-modal__header"><h2 id="tgnotify-about-modal-title"><?php esc_html_e( 'Description and examples', 'tgnotify' ); ?></h2><button type="button" class="button-link tgnotify-modal__close" data-tgnotify-close aria-label="<?php esc_attr_e( 'Close', 'tgnotify' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div>
    <div class="tgnotify-modal__body"><div class="tgnotify-about-content"><?php echo $about_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    ?></div></div>
    <div class="tgnotify-modal__footer"><button type="button" class="button" data-tgnotify-close><?php esc_html_e( 'Close', 'tgnotify' ); ?></button></div>
</dialog>
    <?php endif; ?>
    <dialog id="tgnotify-diagnostics-modal" class="tgnotify-modal" aria-labelledby="tgnotify-diagnostics-modal-title">
    <div class="tgnotify-modal__header"><h2 id="tgnotify-diagnostics-modal-title"><?php esc_html_e( 'Delivery diagnostics', 'tgnotify' ); ?></h2><button type="button" class="button-link tgnotify-modal__close" data-tgnotify-close aria-label="<?php esc_attr_e( 'Close', 'tgnotify' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div>
    <div class="tgnotify-modal__body tgnotify-diagnostics">
        <?php
        $queue_count = (int) ( $queue_overview['count'] ?? 0 );
        $earliest_attempt = $queue_overview['earliest_attempt'] ?? null;
        $scheduled_time = $queue_overview['scheduled'] ?? null;
        $queue_available = ! isset( $queue_overview['error'] );
        $display_time = static fn( $value ) => ! empty( $value ) ? wp_date( $date_format, $value ) : __( 'No data', 'tgnotify' );
        ?>
        <section>
            <h3><?php esc_html_e( 'Message queue:', 'tgnotify' ); ?></h3>
            <?php if ( ! $queue_available ) : ?>
                <p class="tgnotify-state tgnotify-state--error"><?php echo esc_html( $queue_overview['error'] ); ?></p>
            <?php else : ?>
                <p><?php echo esc_html( $queue_count ? sprintf( __( 'Notifications awaiting delivery: %d.', 'tgnotify' ), $queue_count ) : __( 'The message queue is empty.', 'tgnotify' ) ); ?></p>
                <p><?php echo esc_html( sprintf( __( 'Ready: %1$d; delayed: %2$d; processing: %3$d; cancelling: %4$d; expired: %5$d.', 'tgnotify' ),
                    (int) $queue_overview['due'], (int) $queue_overview['delayed'], (int) $queue_overview['processing'], (int) $queue_overview['cancelling'], (int) $queue_overview['expired'] ) ); ?></p>
            <?php endif; ?>
            <p><?php echo esc_html( sprintf( __( 'Oldest queued notification: %s', 'tgnotify' ), $display_time( $queue_overview['oldest'] ?? null ) ) ); ?></p>
            <?php if ( ! empty( $queue_overview['blocked_token'] ) ) : ?><p class="tgnotify-state tgnotify-state--warning"><?php echo esc_html( sprintf( __( '%d notifications paused because the bot token changed.', 'tgnotify' ), $queue_overview['blocked_token'] ) ); ?></p><?php endif; ?>
            <?php if ( ! empty( $queue_overview['capacity_warning'] ) ) : ?><p class="tgnotify-state tgnotify-state--warning"><?php esc_html_e( 'Delivery queue is nearing capacity.', 'tgnotify' ); ?></p><?php endif; ?>
        </section>
        <section>
            <h3><?php esc_html_e( 'Delivery history', 'tgnotify' ); ?></h3>
            <p><?php echo esc_html( sprintf( __( 'Last confirmed successful notification: %s', 'tgnotify' ), $display_time( $queue_overview['last_success'] ?? null ) ) ); ?></p>
            <p><?php echo esc_html( sprintf( __( 'Last unsuccessful or incomplete notification: %s', 'tgnotify' ), $display_time( $queue_overview['last_failure'] ?? null ) ) ); ?></p>
            <p><?php echo esc_html( sprintf( __( 'Last result codes: %s', 'tgnotify' ), ! empty( $queue_overview['last_failure_reasons'] ) ? implode( ', ', $queue_overview['last_failure_reasons'] ) : __( 'No data', 'tgnotify' ) ) ); ?></p>
            <?php if ( in_array( 'message_too_long', $queue_overview['last_failure_reasons'] ?? [], true ) ) : ?><p><?php esc_html_e( 'Telegram refused an oversized message. Shorten the template or select fewer fields.', 'tgnotify' ); ?></p><?php endif; ?>
            <?php if ( ! empty( $queue_overview['repeated_failure_warning'] ) ) : ?><p class="tgnotify-state tgnotify-state--warning"><?php esc_html_e( 'Repeated delivery failures have been observed over at least ten minutes.', 'tgnotify' ); ?></p><?php endif; ?>
            <p><strong><?php esc_html_e( 'Recent delivery problem', 'tgnotify' ); ?>:</strong> <?php echo esc_html( $last_error ? wp_date( $date_format, $last_error['at'] ) . ' — ' . $last_error['message'] : __( 'No data', 'tgnotify' ) ); ?></p>
        </section>
        <section>
            <h3><?php esc_html_e( 'Scheduler', 'tgnotify' ); ?></h3>
            <p><?php echo esc_html( ! $queue_available ? sprintf( __( 'Next delivery attempt: %s', 'tgnotify' ), __( 'No data', 'tgnotify' ) ) : ( $earliest_attempt ? sprintf( __( 'Next delivery attempt: %s', 'tgnotify' ), $display_time( $earliest_attempt ) ) : __( 'No delivery attempt is scheduled.', 'tgnotify' ) ) ); ?></p>
            <p><?php echo esc_html( $scheduled_time ? sprintf( __( 'Next cron event: %s', 'tgnotify' ), $display_time( $scheduled_time ) ) : __( 'No WP-Cron event is scheduled for the queue.', 'tgnotify' ) ); ?></p>
        </section>
    </div>
    <div class="tgnotify-modal__footer"><form method="post" class="tgnotify-action-form tgnotify-clear-queue" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <?php wp_nonce_field( 'tgnotify_clear_queue', 'tgnotify_clear_queue_nonce' ); ?>
        <input type="hidden" name="action" value="tgnotify_clear_queue" />
        <button type="submit" class="button" <?php disabled( ! $queue_count && ! isset( $queue_overview['error'] ) ); ?>><?php esc_html_e( 'Clear message queue', 'tgnotify' ); ?></button>
    </form><button type="button" class="button" data-tgnotify-close><?php esc_html_e( 'Close', 'tgnotify' ); ?></button></div>
</dialog>
</div>
