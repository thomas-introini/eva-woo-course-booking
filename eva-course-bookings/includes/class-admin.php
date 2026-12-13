<?php

/**
 * Admin class.
 *
 * Handles all admin functionality including product metaboxes and admin pages.
 *
 * @package Eva_Course_Bookings
 */

namespace Eva_Course_Bookings;

// Prevent direct file access.
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Class Admin
 */
class Admin
{

    /**
     * Slot repository instance.
     *
     * @var Slot_Repository
     */
    private $slot_repository;

    /**
     * Constructor.
     *
     * @param Slot_Repository $slot_repository Slot repository instance.
     */
    public function __construct(Slot_Repository $slot_repository)
    {
        $this->slot_repository = $slot_repository;

        // Product edit screen.
        add_action('woocommerce_product_options_general_product_data', array($this, 'add_course_enabled_checkbox'));
        add_action('woocommerce_product_options_general_product_data', array($this, 'add_course_skip_slot_checkbox'));
        add_action('woocommerce_process_product_meta', array($this, 'save_course_enabled_checkbox'));
        add_action('woocommerce_process_product_meta', array($this, 'save_course_skip_slot_checkbox'));
        add_action('add_meta_boxes', array($this, 'add_slots_metabox'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));

        // Admin menu.
        add_action('admin_menu', array($this, 'add_admin_menu'));

        // AJAX handlers for admin.
        add_action('wp_ajax_eva_admin_create_slot', array($this, 'ajax_create_slot'));
        add_action('wp_ajax_eva_admin_update_slot', array($this, 'ajax_update_slot'));
        add_action('wp_ajax_eva_admin_delete_slot', array($this, 'ajax_delete_slot'));
        add_action('wp_ajax_eva_admin_toggle_slot_status', array($this, 'ajax_toggle_slot_status'));
        add_action('wp_ajax_eva_admin_bulk_enable', array($this, 'ajax_bulk_enable'));
        add_action('wp_ajax_eva_admin_assign_slot', array($this, 'ajax_assign_slot_to_order_item'));
        add_action('wp_ajax_eva_admin_change_slot', array($this, 'ajax_change_order_item_slot'));
        add_action('wp_ajax_eva_admin_get_product_slots', array($this, 'ajax_get_product_slots'));
        add_action('wp_ajax_eva_admin_save_settings', array($this, 'ajax_save_settings'));
        add_action('wp_ajax_eva_admin_send_reminder', array($this, 'ajax_send_slot_reminder'));
        add_action('wp_ajax_eva_admin_send_reminder_all', array($this, 'ajax_send_slot_reminder_all'));
        add_action('wp_ajax_eva_admin_get_calendar_slots', array($this, 'ajax_get_calendar_slots'));
        add_action('wp_ajax_eva_admin_get_slot_details', array($this, 'ajax_get_slot_details'));

        // Self-test page.
        add_action('admin_menu', array($this, 'add_selftest_page'), 99);

        // Order edit screen metabox.
        add_action('add_meta_boxes', array($this, 'add_order_slots_metabox'));

        // Register settings.
        add_action('admin_init', array($this, 'register_settings'));

        // Handle CSV export early (before any output).
        add_action('admin_init', array($this, 'handle_csv_export'));
    }

    /**
     * Handle CSV export before any output.
     * This must run early to send proper headers.
     */
    public function handle_csv_export()
    {
        // Check if we're on the right page with export parameter.
        if (!isset($_GET['page']) || 'eva-course-bookings' !== $_GET['page']) {
            return;
        }

        if (!isset($_GET['export']) || 'csv' !== $_GET['export']) {
            return;
        }

        if (!isset($_GET['slot_id'])) {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $slot_id = absint($_GET['slot_id']);
        $slot = $this->slot_repository->get_slot($slot_id);

        if (!$slot) {
            return;
        }

        // Get bookings for this slot.
        $bookings = $this->get_orders_for_slot($slot_id);

        // Generate CSV.
        $product = get_post($slot['product_id']);
        $product_name = $product ? sanitize_file_name($product->post_title) : 'corso';
        $date_str = date('Y-m-d', strtotime($slot['start_datetime']));

        $filename = sprintf('prenotazioni-%s-%s.csv', $product_name, $date_str);

        // Send headers.
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');

        // BOM for Excel UTF-8.
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

        // Header row.
        fputcsv($output, array(
            'Ordine',
            'Data Ordine',
            'Nome',
            'Email',
            'Telefono',
            'Partecipanti',
            'Stato Ordine'
        ), ';');

        // Data rows.
        foreach ($bookings as $booking) {
            fputcsv($output, array(
                '#' . $booking['order_id'],
                $booking['order_date'],
                $booking['customer_name'],
                $booking['customer_email'],
                $booking['customer_phone'],
                $booking['quantity'],
                wc_get_order_status_name($booking['order_status'])
            ), ';');
        }

        fclose($output);
        exit;
    }

    /**
     * Enqueue admin assets.
     *
     * @param string $hook Current admin page hook.
     */
    public function enqueue_admin_assets($hook)
    {
        global $post;

        $is_product_edit = ('post.php' === $hook || 'post-new.php' === $hook) &&
            isset($post) && 'product' === $post->post_type;

        $is_plugin_page = strpos($hook, 'eva-course-bookings') !== false;

        // Check for order edit page (both legacy and HPOS).
        $is_order_edit = false;
        if ('post.php' === $hook && isset($post) && 'shop_order' === $post->post_type) {
            $is_order_edit = true;
        }
        // HPOS order edit page.
        if ('woocommerce_page_wc-orders' === $hook) {
            $is_order_edit = true;
        }

        // Check if we're on the settings tab.
        $current_tab = $this->get_current_tab();
        $is_settings_tab = $is_plugin_page && 'impostazioni' === $current_tab;

        if (! $is_product_edit && ! $is_plugin_page && ! $is_order_edit) {
            return;
        }

        // Enqueue WordPress bundled datepicker.
        wp_enqueue_script('jquery-ui-datepicker');
        wp_enqueue_style('jquery-ui-datepicker-style', 'https://code.jquery.com/ui/1.13.2/themes/base/jquery-ui.css', array(), '1.13.2');

        // Enqueue color picker for settings tab.
        if ($is_settings_tab) {
            wp_enqueue_style('wp-color-picker');
            wp_enqueue_script('wp-color-picker');
        }

        // Enqueue admin CSS.
        wp_enqueue_style(
            'eva-course-bookings-admin',
            EVA_COURSE_BOOKINGS_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            EVA_COURSE_BOOKINGS_VERSION
        );

        // Enqueue admin JS.
        wp_enqueue_script(
            'eva-course-bookings-admin',
            EVA_COURSE_BOOKINGS_PLUGIN_URL . 'assets/js/admin.js',
            array('jquery', 'jquery-ui-datepicker'),
            EVA_COURSE_BOOKINGS_VERSION,
            true
        );

        wp_localize_script(
            'eva-course-bookings-admin',
            'evaAdminData',
            array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('eva_admin_nonce'),
                'i18n'    => array(
                    'confirmDelete'     => 'Sei sicuro di voler eliminare questo slot?',
                    'confirmClose'      => 'Sei sicuro di voler chiudere questo slot?',
                    'slotCreated'       => 'Slot creato con successo.',
                    'slotUpdated'       => 'Slot aggiornato con successo.',
                    'slotDeleted'       => 'Slot eliminato con successo.',
                    'errorOccurred'     => 'Si è verificato un errore.',
                    'requiredFields'    => 'Compila tutti i campi obbligatori.',
                    'invalidCapacity'   => 'La capacità deve essere maggiore di 0.',
                ),
            )
        );
    }

    /**
     * Add course enabled checkbox to product general options.
     */
    public function add_course_enabled_checkbox()
    {
        global $post;

        woocommerce_wp_checkbox(
            array(
                'id'          => '_eva_course_enabled',
                'label'       => 'Abilita prenotazione corso',
                'description' => 'Attiva questa opzione per permettere ai clienti di prenotare date e orari per questo prodotto.',
                'value'       => get_post_meta($post->ID, '_eva_course_enabled', true),
            )
        );
    }

    /**
     * Save course enabled checkbox.
     *
     * @param int $post_id Product ID.
     */
    public function save_course_enabled_checkbox($post_id)
    {
        // Verify nonce is handled by WooCommerce.
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $enabled = isset($_POST['_eva_course_enabled']) ? 'yes' : 'no';
        update_post_meta($post_id, '_eva_course_enabled', $enabled);
    }

    /**
     * Add course skip slot checkbox to product general options.
     */
    public function add_course_skip_slot_checkbox()
    {
        global $post;

        woocommerce_wp_checkbox(
            array(
                'id'          => '_eva_course_skip_slot',
                'label'       => 'Permetti prenotazioni future senza specificare data e orario',
                'description' => 'Attiva questa opzione per permettere ai clienti di prenotare un corso senza specificare data e orario.',
                'value'       => get_post_meta($post->ID, '_eva_course_skip_slot', true),
            )
        );
    }

    /**
     * Save course skip slot checkbox.
     *
     * @param int $post_id Product ID.
     */
    public function save_course_skip_slot_checkbox($post_id)
    {
        // Verify nonce is handled by WooCommerce.
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        $skip_slot = isset($_POST['_eva_course_skip_slot']) ? 'yes' : 'no';
        update_post_meta($post_id, '_eva_course_skip_slot', $skip_slot);
    }

    /**
     * Add slots metabox to product edit screen.
     */
    public function add_slots_metabox()
    {
        add_meta_box(
            'eva_course_slots',
            'Date del corso',
            array($this, 'render_slots_metabox'),
            'product',
            'normal',
            'high'
        );
    }

    /**
     * Render slots metabox content.
     *
     * @param WP_Post $post Current post.
     */
    public function render_slots_metabox($post)
    {
        $course_enabled = get_post_meta($post->ID, '_eva_course_enabled', true);
        $slots          = $this->slot_repository->get_slots_for_product($post->ID);

        // Get all slots including past ones for admin view.
        $all_slots = $this->get_all_product_slots($post->ID);

        wp_nonce_field('eva_slots_metabox', 'eva_slots_nonce');
?>
        <div id="eva-slots-container" class="eva-slots-container" data-product-id="<?php echo esc_attr($post->ID); ?>" style="<?php echo 'yes' !== $course_enabled ? 'display:none;' : ''; ?>">

            <!-- Add Slot Form -->
            <div class="eva-add-slot-form">
                <h4>Aggiungi nuovo slot</h4>
                <div class="eva-form-row">
                    <div class="eva-form-field">
                        <label for="eva-slot-date">Data *</label>
                        <input type="text" id="eva-slot-date" class="eva-datepicker" placeholder="gg/mm/aaaa">
                    </div>
                    <div class="eva-form-field">
                        <label for="eva-slot-time">Ora inizio *</label>
                        <input type="time" id="eva-slot-time">
                    </div>
                    <div class="eva-form-field">
                        <label for="eva-slot-end-time">Ora fine</label>
                        <input type="time" id="eva-slot-end-time">
                    </div>
                    <div class="eva-form-field">
                        <label for="eva-slot-capacity">Posti *</label>
                        <input type="number" id="eva-slot-capacity" min="1" value="10">
                    </div>
                    <div class="eva-form-field eva-form-submit">
                        <button type="button" id="eva-add-slot-btn" class="button button-primary">Aggiungi slot</button>
                    </div>
                </div>
            </div>

            <!-- Slots List -->
            <div class="eva-slots-list">
                <h4>Slot esistenti</h4>
                <table class="wp-list-table widefat fixed striped" id="eva-slots-table">
                    <thead>
                        <tr>
                            <th>Data e ora</th>
                            <th>Ora fine</th>
                            <th>Capacità</th>
                            <th>Prenotati</th>
                            <th>Disponibili</th>
                            <th>Stato</th>
                            <th>Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($all_slots)) : ?>
                            <tr class="eva-no-slots">
                                <td colspan="7">Nessuno slot creato. Aggiungi il primo slot sopra.</td>
                            </tr>
                        <?php else : ?>
                            <?php foreach ($all_slots as $slot) : ?>
                                <?php $this->render_slot_row($slot); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Edit Slot Modal -->
            <div id="eva-edit-slot-modal" class="eva-modal" style="display:none;">
                <div class="eva-modal-content">
                    <span class="eva-modal-close">&times;</span>
                    <h3>Modifica slot</h3>
                    <input type="hidden" id="eva-edit-slot-id">
                    <div class="eva-form-row">
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-date">Data *</label>
                            <input type="text" id="eva-edit-slot-date" class="eva-datepicker">
                        </div>
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-time">Ora inizio *</label>
                            <input type="time" id="eva-edit-slot-time">
                        </div>
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-end-time">Ora fine</label>
                            <input type="time" id="eva-edit-slot-end-time">
                        </div>
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-capacity">Posti *</label>
                            <input type="number" id="eva-edit-slot-capacity" min="1">
                        </div>
                    </div>
                    <div class="eva-modal-actions">
                        <button type="button" id="eva-save-slot-btn" class="button button-primary">Salva modifiche</button>
                        <button type="button" class="button eva-modal-cancel">Annulla</button>
                    </div>
                </div>
            </div>
        </div>

        <div id="eva-slots-disabled-notice" style="<?php echo 'yes' === $course_enabled ? 'display:none;' : ''; ?>">
            <p class="description">Attiva l'opzione "Abilita prenotazione corso" nelle opzioni generali per gestire le date del corso.</p>
        </div>
    <?php
    }

    /**
     * Render a single slot row.
     *
     * @param array $slot Slot data.
     */
    private function render_slot_row($slot)
    {
        $slot['dates_locked'] = $this->slot_repository->has_bookings($slot['id']);
        $start_dt   = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime'], wp_timezone());
        $end_dt     = $slot['end_datetime'] ? \DateTime::createFromFormat('Y-m-d H:i:s', $slot['end_datetime'], wp_timezone()) : null;
        $is_past    = $slot['start_datetime'] < current_time('mysql');
        $status_label = 'open' === $slot['status'] ? 'Aperto' : 'Chiuso';
        $status_class = 'open' === $slot['status'] ? 'eva-status-open' : 'eva-status-closed';

        if ($is_past) {
            $status_class .= ' eva-slot-past';
        }
    ?>
        <tr data-slot-id="<?php echo esc_attr($slot['id']); ?>" class="<?php echo esc_attr($status_class); ?>">
            <td>
                <?php echo esc_html($start_dt ? $start_dt->format('d/m/Y H:i') : $slot['start_datetime']); ?>
                <?php if ($is_past) : ?>
                    <span class="eva-past-badge">Passato</span>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html($end_dt ? $end_dt->format('H:i') : '-'); ?></td>
            <td class="eva-capacity"><?php echo esc_html($slot['capacity']); ?></td>
            <td class="eva-booked"><?php echo esc_html($slot['booked']); ?></td>
            <td class="eva-remaining">
                <span class="<?php echo $slot['remaining'] <= 0 ? 'eva-no-remaining' : ''; ?>">
                    <?php echo esc_html($slot['remaining']); ?>
                </span>
            </td>
            <td class="eva-status">
                <span class="eva-status-badge <?php echo esc_attr($status_class); ?>">
                    <?php echo esc_html($status_label); ?>
                </span>
            </td>
            <td class="eva-actions">
                <?php if (! $is_past) : ?>
                    <button type="button" class="button button-small eva-edit-slot"
                        data-slot='<?php echo esc_attr(wp_json_encode($slot)); ?>'>
                        Modifica
                    </button>
                    <button type="button" class="button button-small eva-toggle-status"
                        data-slot-id="<?php echo esc_attr($slot['id']); ?>"
                        data-current-status="<?php echo esc_attr($slot['status']); ?>">
                        <?php echo 'open' === $slot['status'] ? 'Chiudi' : 'Apri'; ?>
                    </button>
                    <?php if (0 === $slot['booked']) : ?>
                        <button type="button" class="button button-small eva-delete-slot"
                            data-slot-id="<?php echo esc_attr($slot['id']); ?>">
                            Elimina
                        </button>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php
    }

    /**
     * Get all slots for a product (including past ones).
     *
     * @param int $product_id Product ID.
     * @return array
     */
    private function get_all_product_slots($product_id)
    {
        $args = array(
            'post_type'      => Slot_Repository::POST_TYPE,
            'posts_per_page' => -1,
            'post_status'    => 'publish',
            'meta_query'     => array(
                array(
                    'key'     => '_eva_product_id',
                    'value'   => $product_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ),
            ),
            'meta_key'       => '_eva_start_datetime',
            'orderby'        => 'meta_value',
            'order'          => 'ASC',
        );

        $posts = get_posts($args);
        $slots = array();

        foreach ($posts as $post) {
            $capacity = absint(get_post_meta($post->ID, '_eva_capacity', true));
            $booked   = absint(get_post_meta($post->ID, '_eva_booked', true));

            $slots[] = array(
                'id'             => $post->ID,
                'product_id'     => absint(get_post_meta($post->ID, '_eva_product_id', true)),
                'start_datetime' => get_post_meta($post->ID, '_eva_start_datetime', true),
                'end_datetime'   => get_post_meta($post->ID, '_eva_end_datetime', true),
                'capacity'       => $capacity,
                'booked'         => $booked,
                'remaining'      => max(0, $capacity - $booked),
                'status'         => get_post_meta($post->ID, '_eva_status', true) ?: 'open',
            );
        }

        return $slots;
    }

    /**
     * Add admin menu pages.
     */
    public function add_admin_menu()
    {
        add_submenu_page(
            'woocommerce',
            'Corsi',
            'Corsi',
            'manage_woocommerce',
            'eva-course-bookings',
            array($this, 'render_main_page')
        );
    }

    /**
     * Get current tab.
     *
     * @return string
     */
    private function get_current_tab()
    {
        return isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key($_GET['tab']) : 'calendario';
    }

    /**
     * Render the main page with tabs.
     */
    public function render_main_page()
    {
        $current_tab = $this->get_current_tab();

        // Get count of pending bookings for badge.
        $pending_count = $this->get_pending_bookings_count();
        $pending_badge = $pending_count > 0 ? ' <span class="eva-pending-badge">' . $pending_count . '</span>' : '';
        $gift_count = $this->get_pending_gift_deliveries_count();
        $gift_badge = $gift_count > 0 ? ' <span class="eva-pending-badge">' . $gift_count . '</span>' : '';

        $tabs = array(
            'calendario'    => 'Calendario',
            'prenotazioni'  => 'Prenotazioni',
            'da_prenotare'  => 'Da prenotare' . $pending_badge,
            'corsi'         => 'Corsi abilitati',
            'invii_regalo'  => 'Invii regalo' . $gift_badge,
            'impostazioni'  => 'Impostazioni',
        );

    ?>
        <div class="wrap eva-main-page">
            <h1>Corsi</h1>

            <nav class="nav-tab-wrapper eva-tab-wrapper">
                <?php foreach ($tabs as $tab_id => $tab_name) : ?>
                    <?php
                    $tab_url = add_query_arg(array(
                        'page' => 'eva-course-bookings',
                        'tab'  => $tab_id,
                    ), admin_url('admin.php'));
                    $active_class = ($current_tab === $tab_id) ? 'nav-tab-active' : '';
                    ?>
                    <a href="<?php echo esc_url($tab_url); ?>" class="nav-tab <?php echo esc_attr($active_class); ?>">
                        <?php echo wp_kses($tab_name, array('span' => array('class' => array()))); ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="eva-tab-content">
                <?php
                switch ($current_tab) {
                    case 'da_prenotare':
                        $this->render_pending_bookings_content();
                        break;
                    case 'corsi':
                        $this->render_bulk_enable_content();
                        break;
                    case 'impostazioni':
                        $this->render_settings_content();
                        Plugin::get_instance()->gift_admin->render_settings();
                        break;
                    case 'invii_regalo':
                        Plugin::get_instance()->gift_admin->render_deliveries();
                        break;
                    case 'prenotazioni':
                        $this->render_bookings_content();
                        break;
                    case 'calendario':
                    default:
                        $this->render_calendar_content();
                        break;
                }
                ?>
            </div>
        </div>
    <?php
    }

    /**
     * Validate calendar requests before querying slot metadata.
     */
    private function get_calendar_filters($request)
    {
        $month = $request['month'] ?? current_time('Y-m');
        $product_id = $request['product_id'] ?? '0';
        $status = $request['status'] ?? '';
        if (! is_string($month) || ! preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/', $month) || (int) substr($month, 0, 4) < 1 ||
            ! is_scalar($product_id) || ! preg_match('/^[0-9]+$/', (string) $product_id) ||
            ! in_array($status, array('', 'open', 'closed'), true)) {
            return new \WP_Error('invalid_filters', 'Mese o filtri non validi.');
        }

        return array('month' => $month, 'product_id' => absint($product_id), 'status' => $status);
    }

    public function render_calendar_content()
    {
        $filters = $this->get_calendar_filters($_GET);
        if (is_wp_error($filters)) {
            echo '<div class="notice notice-error"><p>' . esc_html($filters->get_error_message()) . '</p></div>';
            $filters = $this->get_calendar_filters(array());
        }
        $courses = $this->get_course_products();
        ?>
        <div id="eva-calendar-content">
            <form id="eva-calendar-filters" class="eva-filters" method="get">
                <input type="hidden" name="page" value="eva-course-bookings">
                <input type="hidden" name="tab" value="calendario">
                <input type="hidden" name="month" value="<?php echo esc_attr($filters['month']); ?>">
                <label for="eva-calendar-product">Corso</label>
                <select id="eva-calendar-product" name="product_id">
                    <option value="0">Tutti i corsi</option>
                    <?php foreach ($courses as $product) : ?>
                        <option value="<?php echo esc_attr($product->ID); ?>" <?php selected($filters['product_id'], $product->ID); ?>><?php echo esc_html($product->post_title); ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="eva-calendar-status">Stato</label>
                <select id="eva-calendar-status" name="status">
                    <option value="">Tutti gli stati</option>
                    <option value="open" <?php selected($filters['status'], 'open'); ?>>Aperto</option>
                    <option value="closed" <?php selected($filters['status'], 'closed'); ?>>Chiuso</option>
                </select>
                <button type="submit" class="button">Filtra</button>
            </form>
            <p id="eva-calendar-message" role="status" aria-live="polite"></p>
            <div id="eva-calendar-view"><?php $this->render_calendar_month($filters); ?></div>
        </div>
        <dialog id="eva-slot-details-modal" class="eva-slot-dialog" aria-labelledby="eva-slot-dialog-title">
            <div class="eva-dialog-header">
                <h2 id="eva-slot-dialog-title">Dettaglio slot e prenotazioni</h2>
                <button type="button" class="button eva-dialog-close" aria-label="Chiudi dettagli slot" autofocus>&times;</button>
            </div>
            <div class="eva-dialog-body" aria-live="polite"></div>
        </dialog>
        <dialog id="eva-slot-create-modal" class="eva-slot-dialog eva-slot-create-dialog" aria-labelledby="eva-slot-create-title">
            <div class="eva-dialog-header">
                <h2 id="eva-slot-create-title">Crea slot</h2>
                <button type="button" class="button eva-dialog-close" aria-label="Chiudi creazione slot">&times;</button>
            </div>
            <div class="eva-dialog-body">
                <?php if (empty($courses)) : ?>
                    <p>Abilita e pubblica almeno un corso prima di creare uno slot.</p>
                <?php else : ?>
                    <form id="eva-create-slot-form">
                        <fieldset>
                            <div class="eva-form-field">
                                <label for="eva-create-product">Corso *</label>
                                <select id="eva-create-product" name="product_id" required autofocus>
                                    <option value="">Scegli un corso</option>
                                    <?php foreach ($courses as $product) : ?>
                                        <option value="<?php echo esc_attr($product->ID); ?>"><?php echo esc_html($product->post_title); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="eva-form-row">
                                <div class="eva-form-field">
                                    <label for="eva-create-date">Data *</label>
                                    <input type="date" id="eva-create-date" name="date" min="<?php echo esc_attr(current_time('Y-m-d')); ?>" required>
                                </div>
                                <div class="eva-form-field">
                                    <label for="eva-create-time">Ora inizio *</label>
                                    <input type="time" id="eva-create-time" name="time" required>
                                </div>
                                <div class="eva-form-field">
                                    <label for="eva-create-end-time">Ora fine</label>
                                    <input type="time" id="eva-create-end-time" name="end_time">
                                </div>
                                <div class="eva-form-field">
                                    <label for="eva-create-capacity">Posti *</label>
                                    <input type="number" id="eva-create-capacity" name="capacity" min="1" step="1" value="10" required>
                                </div>
                            </div>
                            <p class="description">Lo slot sarà aperto alle prenotazioni. L’eventuale ora di fine deve seguire l’inizio nello stesso giorno.</p>
                        </fieldset>
                        <p id="eva-create-slot-feedback" role="status" aria-live="polite"></p>
                        <div class="eva-modal-actions">
                            <button type="submit" class="button button-primary">Crea slot</button>
                            <button type="button" class="button eva-create-cancel">Annulla</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </dialog>
        <?php
    }

    private function render_calendar_month($filters)
    {
        $month = new \DateTimeImmutable($filters['month'] . '-01 00:00:00', wp_timezone());
        $result = $this->slot_repository->get_all_slots(array(
            'product_id' => $filters['product_id'],
            'status' => $filters['status'],
            'date_from' => $month->format('Y-m-d'),
            'date_to' => $month->format('Y-m-t'),
            'per_page' => -1,
        ));
        $days = array();
        foreach ($result['slots'] as $slot) {
            $days[substr($slot['start_datetime'], 0, 10)][] = $slot;
        }
        $first_day = $month->modify('-' . ((int) $month->format('N') - 1) . ' days');
        $today = current_time('Y-m-d');
        $now = current_time('mysql');
        $months = array('Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre');
        ?>
        <div class="eva-calendar-toolbar">
            <h2 id="eva-calendar-heading" tabindex="-1"><?php echo esc_html($months[(int) $month->format('n') - 1] . ' ' . $month->format('Y')); ?></h2>
            <div class="eva-calendar-navigation">
                <?php foreach (array('Mese precedente' => $month->modify('-1 month')->format('Y-m'), 'Oggi' => current_time('Y-m'), 'Mese successivo' => $month->modify('+1 month')->format('Y-m')) as $label => $target) : ?>
                    <a class="button eva-calendar-nav" data-month="<?php echo esc_attr($target); ?>" href="<?php echo esc_url(add_query_arg(array_merge($filters, array('month' => $target, 'page' => 'eva-course-bookings', 'tab' => 'calendario')), admin_url('admin.php'))); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <p class="description">Clicca su un giorno da oggi in poi per creare uno slot, oppure su uno slot per vedere le prenotazioni.</p>
        <p class="description">Posti prenotati / capacità · Aperto · Chiuso · Completo · Passato</p>
        <?php if (empty($result['slots'])) : ?><p>Nessuno slot trovato per questo mese.</p><?php endif; ?>
        <div class="eva-calendar-scroll" role="region" aria-label="Calendario mensile corsi" tabindex="0">
            <table class="eva-calendar-grid" aria-labelledby="eva-calendar-heading">
                <thead><tr><?php foreach (array('Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato', 'Domenica') as $weekday) : ?><th scope="col"><?php echo esc_html($weekday); ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php for ($week = 0; $week < 6; $week++) : ?>
                        <tr>
                            <?php for ($weekday = 0; $weekday < 7; $weekday++) :
                                $day = $first_day->modify('+' . ($week * 7 + $weekday) . ' days');
                                $date = $day->format('Y-m-d');
                                $in_month = $day->format('Y-m') === $filters['month'];
                                $can_create = $in_month && $date >= $today;
                                ?>
                                <td class="<?php echo $in_month ? 'eva-calendar-day' : 'eva-calendar-outside'; ?> <?php echo $date === $today ? 'eva-calendar-today' : ''; ?> <?php echo $can_create ? 'eva-calendar-creatable' : ''; ?>" <?php if ($can_create) : ?>data-create-date="<?php echo esc_attr($date); ?>"<?php endif; ?>>
                                    <?php if ($can_create) : ?><button type="button" class="eva-calendar-create" aria-label="<?php echo esc_attr('Crea slot per il ' . $day->format('d/m/Y')); ?>"><?php endif; ?>
                                        <time datetime="<?php echo esc_attr($date); ?>" <?php if ($date === $today) : ?>aria-current="date"<?php endif; ?>><?php echo esc_html($day->format('j')); ?></time>
                                    <?php if ($can_create) : ?><span aria-hidden="true">+ Slot</span></button><?php endif; ?>
                                    <?php foreach ($in_month ? ($days[$date] ?? array()) : array() as $slot) :
                                        $product = get_post($slot['product_id']);
                                        $name = $product ? $product->post_title : 'Prodotto eliminato';
                                        $past = $slot['start_datetime'] < $now;
                                        $closed = 'closed' === $slot['status'];
                                        ?>
                                        <a class="eva-calendar-slot <?php echo $closed ? 'eva-calendar-closed' : ''; ?> <?php echo $past ? 'eva-calendar-past' : ''; ?>"
                                            data-slot-id="<?php echo esc_attr($slot['id']); ?>" href="<?php echo esc_url(admin_url('admin.php?page=eva-course-bookings&tab=prenotazioni&view=slot&slot_id=' . $slot['id'])); ?>">
                                            <strong><?php echo esc_html(substr($slot['start_datetime'], 11, 5) . ' · ' . $name); ?></strong>
                                            <span><?php echo esc_html($slot['booked'] . ' / ' . $slot['capacity'] . ' posti'); ?></span>
                                            <span class="eva-calendar-slot-status"><?php echo $closed ? 'Chiuso' : 'Aperto'; ?><?php echo $slot['remaining'] <= 0 ? ' · Completo' : ''; ?><?php echo $past ? ' · Passato' : ''; ?></span>
                                        </a>
                                    <?php endforeach; ?>
                                </td>
                            <?php endfor; ?>
                        </tr>
                    <?php endfor; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function ajax_get_calendar_slots()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');
        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'), 403);
        }
        $filters = $this->get_calendar_filters($_POST);
        if (is_wp_error($filters)) {
            wp_send_json_error(array('message' => $filters->get_error_message()), 400);
        }
        ob_start();
        $this->render_calendar_month($filters);
        wp_send_json_success(array('html' => ob_get_clean(), 'month' => $filters['month']));
    }

    public function ajax_get_slot_details()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');
        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'), 403);
        }
        $slot_id = isset($_POST['slot_id']) && is_scalar($_POST['slot_id']) ? filter_var($_POST['slot_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) : false;
        if (! $slot_id || ! $this->slot_repository->get_slot($slot_id)) {
            wp_send_json_error(array('message' => 'Slot non trovato.'), 404);
        }
        ob_start();
        $this->render_slot_bookings_content($slot_id, true);
        wp_send_json_success(array('html' => ob_get_clean()));
    }

    /**
     * Render the bookings tab content.
     */
    public function render_bookings_content()
    {
        // Check if viewing a specific slot's bookings.
        $view = isset($_GET['view']) ? sanitize_text_field($_GET['view']) : '';
        $slot_id = isset($_GET['slot_id']) ? absint($_GET['slot_id']) : 0;

        if ('slot' === $view && $slot_id) {
            $this->render_slot_bookings_content($slot_id);
            return;
        }

        // Handle filters.
        $filters = array(
            'product_id' => isset($_GET['product_id']) ? absint($_GET['product_id']) : 0,
            'status'     => isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : '',
            'date_from'  => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '',
            'date_to'    => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '',
            'page'       => isset($_GET['paged']) ? absint($_GET['paged']) : 1,
            'per_page'   => 20,
        );

        $result = $this->slot_repository->get_all_slots($filters);
        $slots  = $result['slots'];

        // Get products for filter dropdown.
        $products = $this->get_course_products();
    ?>
        <div class="eva-bookings-content">
            <!-- Filters -->
            <div class="eva-filters">
                <form method="get" action="">
                    <input type="hidden" name="page" value="eva-course-bookings">
                    <input type="hidden" name="tab" value="prenotazioni">

                    <select name="product_id">
                        <option value="">Tutti i prodotti</option>
                        <?php foreach ($products as $product) : ?>
                            <option value="<?php echo esc_attr($product->ID); ?>" <?php selected($filters['product_id'], $product->ID); ?>>
                                <?php echo esc_html($product->post_title); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="status">
                        <option value="">Tutti gli stati</option>
                        <option value="open" <?php selected($filters['status'], 'open'); ?>>Aperto</option>
                        <option value="closed" <?php selected($filters['status'], 'closed'); ?>>Chiuso</option>
                    </select>

                    <input type="text" name="date_from" class="eva-datepicker" placeholder="Data da"
                        value="<?php echo esc_attr($filters['date_from']); ?>">

                    <input type="text" name="date_to" class="eva-datepicker" placeholder="Data a"
                        value="<?php echo esc_attr($filters['date_to']); ?>">

                    <button type="submit" class="button">Filtra</button>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=eva-course-bookings&tab=prenotazioni')); ?>" class="button">Reset</a>
                </form>
            </div>

            <!-- Slots Table -->
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Prodotto</th>
                        <th>Data e ora</th>
                        <th>Ora fine</th>
                        <th>Capacità</th>
                        <th>Prenotati</th>
                        <th>Disponibili</th>
                        <th>Stato</th>
                        <th>Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($slots)) : ?>
                        <tr>
                            <td colspan="8">Nessuno slot trovato.</td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ($slots as $slot) : ?>
                            <?php $this->render_admin_slot_row($slot); ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <!-- Pagination -->
            <?php if ($result['total_pages'] > 1) : ?>
                <div class="tablenav">
                    <div class="tablenav-pages">
                        <?php
                        echo paginate_links(
                            array(
                                'base'      => add_query_arg('paged', '%#%'),
                                'format'    => '',
                                'current'   => $filters['page'],
                                'total'     => $result['total_pages'],
                                'prev_text' => '&laquo;',
                                'next_text' => '&raquo;',
                            )
                        );
                        ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    <?php
    }

    /**
     * Render the slot bookings detail content.
     *
     * @param int $slot_id Slot ID.
     */
    private function render_slot_bookings_content($slot_id, $in_modal = false)
    {
        $slot = $this->slot_repository->get_slot($slot_id);

        if (!$slot) {
            echo '<div class="eva-slot-not-found"><p>Slot non trovato. <a href="' . esc_url(admin_url('admin.php?page=eva-course-bookings&tab=prenotazioni')) . '">← Torna alla lista</a></p></div>';
            return;
        }

        $product = get_post($slot['product_id']);
        $product_name = $product ? $product->post_title : 'Prodotto eliminato';
        $start_dt = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime'], wp_timezone());
        $end_dt = $slot['end_datetime'] ? \DateTime::createFromFormat('Y-m-d H:i:s', $slot['end_datetime'], wp_timezone()) : null;

        // Get all orders with items booked for this slot.
        $bookings = $this->get_orders_for_slot($slot_id);
    ?>
        <div class="eva-slot-bookings-content">
            <?php if (! $in_modal) : ?>
            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=eva-course-bookings&tab=prenotazioni')); ?>" class="button">← Torna alla lista</a>
            </p>

            <h2>Dettaglio slot</h2>
            <?php endif; ?>

            <div class="eva-slot-info-card">
                <table class="form-table">
                    <tr>
                        <th>Prodotto</th>
                        <td>
                            <a href="<?php echo esc_url(get_edit_post_link($slot['product_id'])); ?>">
                                <?php echo esc_html($product_name); ?>
                            </a>
                        </td>
                    </tr>
                    <tr>
                        <th>Data e ora</th>
                        <td>
                            <?php
                            echo esc_html($start_dt ? $start_dt->format('d/m/Y H:i') : $slot['start_datetime']);
                            if ($end_dt) {
                                echo ' - ' . esc_html($end_dt->format('H:i'));
                            }
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Capacità</th>
                        <td><?php echo esc_html($slot['capacity']); ?> posti</td>
                    </tr>
                    <tr>
                        <th>Prenotati</th>
                        <td><strong><?php echo esc_html($slot['booked']); ?></strong> posti</td>
                    </tr>
                    <tr>
                        <th>Disponibili</th>
                        <td>
                            <span class="<?php echo $slot['remaining'] <= 0 ? 'eva-no-remaining' : ''; ?>">
                                <?php echo esc_html($slot['remaining']); ?>
                            </span> posti
                        </td>
                    </tr>
                    <tr>
                        <th>Stato</th>
                        <td>
                            <span class="eva-status-badge <?php echo 'open' === $slot['status'] ? 'eva-status-open' : 'eva-status-closed'; ?>">
                                <?php echo 'open' === $slot['status'] ? 'Aperto' : 'Chiuso'; ?>
                            </span>
                        </td>
                    </tr>
                </table>
            </div>

            <?php if ($in_modal && $slot['start_datetime'] >= current_time('mysql')) :
                $dates_locked = $this->slot_repository->has_bookings($slot_id);
                ?>
                <details class="eva-slot-edit-section">
                    <summary>Modifica slot</summary>
                    <input type="hidden" id="eva-edit-slot-id" value="<?php echo esc_attr($slot_id); ?>">
                    <?php if ($dates_locked) : ?><p>Data e orari bloccati: lo slot ha uno storico prenotazioni.</p><?php endif; ?>
                    <div class="eva-form-row">
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-date">Data *</label>
                            <input type="date" id="eva-edit-slot-date" min="<?php echo esc_attr(current_time('Y-m-d')); ?>" value="<?php echo esc_attr($start_dt ? $start_dt->format('Y-m-d') : ''); ?>" <?php disabled($dates_locked); ?>>
                        </div>
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-time">Ora inizio *</label>
                            <input type="time" id="eva-edit-slot-time" value="<?php echo esc_attr($start_dt ? $start_dt->format('H:i') : ''); ?>" <?php disabled($dates_locked); ?>>
                        </div>
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-end-time">Ora fine</label>
                            <input type="time" id="eva-edit-slot-end-time" value="<?php echo esc_attr($end_dt ? $end_dt->format('H:i') : ''); ?>" <?php disabled($dates_locked); ?>>
                        </div>
                        <div class="eva-form-field">
                            <label for="eva-edit-slot-capacity">Posti *</label>
                            <input type="number" id="eva-edit-slot-capacity" min="<?php echo esc_attr(max(1, $slot['booked'])); ?>" step="1" value="<?php echo esc_attr($slot['capacity']); ?>">
                        </div>
                    </div>
                    <p>
                        <button type="button" id="eva-save-slot-btn" class="button button-primary">Salva modifiche</button>
                        <button type="button" class="button eva-toggle-status" data-slot-id="<?php echo esc_attr($slot_id); ?>" data-current-status="<?php echo esc_attr($slot['status']); ?>"><?php echo 'open' === $slot['status'] ? 'Chiudi slot' : 'Apri slot'; ?></button>
                    </p>
                </details>
            <?php elseif ($in_modal) : ?>
                <p class="description">Slot passato: modifiche non disponibili.</p>
            <?php endif; ?>

            <h2>Storico prenotazioni (<?php echo count($bookings); ?>)</h2>
            <p class="description">Lo storico include ordini annullati e rimborsati. I posti attualmente prenotati sono indicati nel riepilogo slot.</p>

            <?php if (empty($bookings)) : ?>
                <p>Nessuna prenotazione per questo slot.</p>
            <?php else : ?>
                <div class="eva-bookings-table-scroll" role="region" aria-label="Storico prenotazioni" tabindex="0">
                <table class="wp-list-table widefat fixed striped" id="eva-slot-bookings-table"
                    data-slot-id="<?php echo esc_attr($slot_id); ?>"
                    data-course-name="<?php echo esc_attr($product_name); ?>"
                    data-course-date="<?php echo esc_attr($start_dt ? $start_dt->format('d/m/Y') : ''); ?>"
                    data-course-time="<?php echo esc_attr($start_dt ? $start_dt->format('H:i') : ''); ?>"
                    data-course-end-time="<?php echo esc_attr($end_dt ? $end_dt->format('H:i') : ''); ?>">
                    <thead>
                        <tr>
                            <th>Ordine</th>
                            <th>Data ordine</th>
                            <th>Cliente</th>
                            <th>Email</th>
                            <th>Telefono</th>
                            <th>Partecipanti</th>
                            <th>Stato ordine</th>
                            <th>Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bookings as $booking) : ?>
                            <tr data-order-id="<?php echo esc_attr($booking['order_id']); ?>"
                                data-customer-name="<?php echo esc_attr($booking['customer_name']); ?>"
                                data-customer-email="<?php echo esc_attr($booking['customer_email']); ?>"
                                data-item-id="<?php echo esc_attr($booking['item_id']); ?>"
                                data-product-id="<?php echo esc_attr($booking['product_id']); ?>"
                                data-quantity="<?php echo esc_attr($booking['quantity']); ?>">
                                <td>
                                    <a href="<?php echo esc_url($booking['edit_url']); ?>">
                                        <strong>#<?php echo esc_html($booking['order_id']); ?></strong>
                                    </a>
                                </td>
                                <td><?php echo esc_html($booking['order_date']); ?></td>
                                <td><?php echo esc_html($booking['customer_name']); ?></td>
                                <td>
                                    <a href="mailto:<?php echo esc_attr($booking['customer_email']); ?>">
                                        <?php echo esc_html($booking['customer_email']); ?>
                                    </a>
                                </td>
                                <td><?php echo esc_html($booking['customer_phone'] ?: '-'); ?></td>
                                <td><strong><?php echo esc_html($booking['quantity']); ?></strong></td>
                                <td>
                                    <span class="order-status status-<?php echo esc_attr($booking['order_status']); ?>">
                                        <?php echo esc_html(wc_get_order_status_name($booking['order_status'])); ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="<?php echo esc_url($booking['edit_url']); ?>" class="button button-small">
                                        Vedi ordine
                                    </a>
                                    <?php if (! empty($booking['customer_email']) && is_email($booking['customer_email'])) : ?>
                                        <button type="button" class="button button-small eva-send-reminder-single" title="Invia promemoria">
                                            ✉ Promemoria
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($in_modal && $booking['can_move']) : ?>
                                        <button type="button" class="button button-small eva-move-reservation" aria-label="<?php echo esc_attr(sprintf('Sposta prenotazione ordine #%d, %d partecipanti', $booking['order_id'], $booking['quantity'])); ?>">Sposta prenotazione</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th colspan="5" style="text-align: right;"><strong>Totale partecipanti (storico):</strong></th>
                            <th colspan="3">
                                <strong>
                                    <?php
                                    $total = array_sum(array_column($bookings, 'quantity'));
                                    echo esc_html($total);
                                    ?>
                                </strong>
                            </th>
                        </tr>
                    </tfoot>
                </table>
                </div>

                <div class="eva-slot-actions" style="margin-top: 20px;">
                    <h3>Azioni</h3>
                    <p>
                        <button type="button" id="eva-send-reminder-all" class="button button-primary" data-slot-id="<?php echo esc_attr($slot_id); ?>">
                            ✉ Invia promemoria a tutti i partecipanti
                        </button>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=eva-course-bookings&tab=prenotazioni&view=slot&slot_id=' . $slot_id . '&export=csv')); ?>"
                            class="button">
                            Scarica CSV
                        </a>
                    </p>
                    <p class="description">
                        Il promemoria verrà inviato solo ai partecipanti con un indirizzo email valido.
                        Puoi configurare il contenuto dell'email in <a href="<?php echo esc_url(admin_url('admin.php?page=wc-settings&tab=email&section=eva_course_reminder')); ?>">WooCommerce → Impostazioni → Email → Promemoria corso</a>.
                    </p>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($in_modal) : ?>
            <section class="eva-reservation-move" aria-labelledby="eva-move-heading" hidden>
                <button type="button" class="button eva-move-cancel">← Torna alle prenotazioni</button>
                <h2 id="eva-move-heading">Sposta prenotazione</h2>
                <p class="eva-move-summary"></p>
                <p>Corso: <strong><?php echo esc_html($product_name); ?></strong></p>
                <p>Slot attuale: <strong><?php echo esc_html(Plugin::format_datetime_italian($slot['start_datetime'])); ?></strong></p>
                <label for="eva-move-destination"><strong>Nuovo slot dello stesso corso</strong></label>
                <select id="eva-move-destination" disabled><option value="">Caricamento slot...</option></select>
                <p class="eva-move-feedback" role="status" aria-live="polite"></p>
                <button type="button" class="button eva-move-reload">Aggiorna disponibilità</button>
                <p class="eva-move-review"></p>
                <p class="description">Lo spostamento include tutti i partecipanti di questa prenotazione. La disponibilità viene verificata al salvataggio. Nessuna email automatica: puoi inviare un promemoria dallo slot di destinazione.</p>
                <button type="button" class="button button-primary eva-move-confirm" disabled>Conferma spostamento</button>
            </section>
        <?php endif; ?>
    <?php
    }

    /**
     * Get orders that have items booked for a specific slot.
     *
     * @param int $slot_id Slot ID.
     * @return array Array of booking data.
     */
    private function get_orders_for_slot($slot_id)
    {
        global $wpdb;

        // Query order items with this slot ID.
        // This works with both legacy and HPOS.
        $order_item_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta
                 WHERE meta_key = '_eva_slot_id' AND meta_value = %s",
                $slot_id
            )
        );

        if (empty($order_item_ids)) {
            return array();
        }

        $bookings = array();
        $slot = $this->slot_repository->get_slot($slot_id);

        foreach ($order_item_ids as $order_item_id) {
            // Get the order ID for this item.
            $order_id = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT order_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_item_id = %d",
                    $order_item_id
                )
            );

            if (!$order_id) {
                continue;
            }

            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
            }

            $item = $order->get_item($order_item_id);
            if (! $item instanceof \WC_Order_Item_Product) {
                continue;
            }
            // Use the quantity that actually reserved seats.
            $quantity = $item->get_meta('_eva_slot_qty');
            if (!$quantity) {
                $quantity = $item->get_quantity();
            }

            // Build edit URL (works with HPOS).
            $edit_url = $order->get_edit_order_url();

            $bookings[] = array(
                'item_id'        => $item->get_id(),
                'product_id'     => $item->get_product_id(),
                'can_move'       => $this->can_move_reservation($order, $item, $slot),
                'order_id'       => $order->get_id(),
                'order_date'     => $order->get_date_created() ? $order->get_date_created()->format('d/m/Y H:i') : '',
                'customer_name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                'customer_email' => $order->get_billing_email(),
                'customer_phone' => $order->get_billing_phone(),
                'quantity'       => (int) $quantity,
                'order_status'   => $order->get_status(),
                'edit_url'       => $edit_url,
            );
        }

        // Sort by order date descending.
        usort($bookings, function ($a, $b) {
            return strcmp($b['order_date'], $a['order_date']);
        });

        return $bookings;
    }

    private function can_move_reservation($order, $item, $slot)
    {
        return $item instanceof \WC_Order_Item_Product && $slot &&
            ! $order->has_status(array('cancelled', 'refunded', 'failed', 'trash')) &&
            'yes' === $item->get_meta('_eva_seats_reserved') &&
            (int) $slot['product_id'] === $item->get_product_id() &&
            $slot['start_datetime'] >= current_time('mysql');
    }

    /**
     * Render a slot row in the admin page.
     *
     * @param array $slot Slot data.
     */
    private function render_admin_slot_row($slot)
    {
        $product      = get_post($slot['product_id']);
        $product_name = $product ? $product->post_title : 'Prodotto eliminato';
        $start_dt     = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime'], wp_timezone());
        $end_dt       = $slot['end_datetime'] ? \DateTime::createFromFormat('Y-m-d H:i:s', $slot['end_datetime'], wp_timezone()) : null;
        $is_past      = $slot['start_datetime'] < current_time('mysql');
        $status_label = 'open' === $slot['status'] ? 'Aperto' : 'Chiuso';
        $status_class = 'open' === $slot['status'] ? 'eva-status-open' : 'eva-status-closed';
    ?>
        <tr data-slot-id="<?php echo esc_attr($slot['id']); ?>" class="<?php echo $is_past ? 'eva-slot-past' : ''; ?>">
            <td>
                <a href="<?php echo esc_url(get_edit_post_link($slot['product_id'])); ?>">
                    <?php echo esc_html($product_name); ?>
                </a>
            </td>
            <td>
                <?php echo esc_html($start_dt ? $start_dt->format('d/m/Y H:i') : $slot['start_datetime']); ?>
                <?php if ($is_past) : ?>
                    <span class="eva-past-badge">Passato</span>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html($end_dt ? $end_dt->format('H:i') : '-'); ?></td>
            <td><?php echo esc_html($slot['capacity']); ?></td>
            <td><?php echo esc_html($slot['booked']); ?></td>
            <td>
                <span class="<?php echo $slot['remaining'] <= 0 ? 'eva-no-remaining' : ''; ?>">
                    <?php echo esc_html($slot['remaining']); ?>
                </span>
            </td>
            <td>
                <span class="eva-status-badge <?php echo esc_attr($status_class); ?>">
                    <?php echo esc_html($status_label); ?>
                </span>
            </td>
            <td>
                <?php if ($slot['booked'] > 0) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=eva-course-bookings&tab=prenotazioni&view=slot&slot_id=' . $slot['id'])); ?>"
                        class="button button-small">
                        Vedi prenotazioni
                    </a>
                <?php endif; ?>
                <?php if (! $is_past) : ?>
                    <button type="button" class="button button-small eva-toggle-status"
                        data-slot-id="<?php echo esc_attr($slot['id']); ?>"
                        data-current-status="<?php echo esc_attr($slot['status']); ?>">
                        <?php echo 'open' === $slot['status'] ? 'Chiudi' : 'Apri'; ?>
                    </button>
                    <?php if (0 === $slot['booked']) : ?>
                        <button type="button" class="button button-small eva-delete-slot"
                            data-slot-id="<?php echo esc_attr($slot['id']); ?>">
                            Elimina
                        </button>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php
    }

    /**
     * Get products with course booking enabled.
     *
     * @return array Array of WP_Post objects.
     */
    private function get_course_products()
    {
        return get_posts(
            array(
                'post_type'      => 'product',
                'posts_per_page' => -1,
                'post_status'    => 'publish',
                'meta_query'     => array(
                    array(
                        'key'     => '_eva_course_enabled',
                        'value'   => 'yes',
                        'compare' => '=',
                    ),
                ),
                'orderby'        => 'title',
                'order'          => 'ASC',
            )
        );
    }

    /**
     * Render bulk enable tab content.
     */
    public function render_bulk_enable_content()
    {
        // Get all products.
        $products = get_posts(
            array(
                'post_type'      => 'product',
                'posts_per_page' => -1,
                'post_status'    => 'publish',
                'orderby'        => 'title',
                'order'          => 'ASC',
            )
        );
    ?>
        <div class="eva-bulk-enable-content">
            <p>Seleziona i prodotti per i quali vuoi abilitare la prenotazione corsi.</p>

            <form id="eva-bulk-enable-form">
                <?php wp_nonce_field('eva_bulk_enable', 'eva_bulk_nonce'); ?>

                <div class="eva-bulk-actions">
                    <button type="button" id="eva-select-all" class="button">Seleziona tutti</button>
                    <button type="button" id="eva-deselect-all" class="button">Deseleziona tutti</button>
                    <button type="submit" class="button button-primary">Abilita selezionati</button>
                </div>

                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 30px;"><input type="checkbox" id="eva-check-all"></th>
                            <th>Prodotto</th>
                            <th>Stato attuale</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($products as $product) : ?>
                            <?php
                            $enabled = 'yes' === get_post_meta($product->ID, '_eva_course_enabled', true);
                            ?>
                            <tr>
                                <td>
                                    <input type="checkbox" name="product_ids[]" value="<?php echo esc_attr($product->ID); ?>"
                                        <?php checked($enabled); ?>>
                                </td>
                                <td>
                                    <a href="<?php echo esc_url(get_edit_post_link($product->ID)); ?>">
                                        <?php echo esc_html($product->post_title); ?>
                                    </a>
                                </td>
                                <td>
                                    <?php if ($enabled) : ?>
                                        <span class="eva-status-badge eva-status-open">Abilitato</span>
                                    <?php else : ?>
                                        <span class="eva-status-badge eva-status-closed">Non abilitato</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
        </div>
    <?php
    }

    private function get_pending_gift_deliveries_count()
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_itemmeta
             WHERE meta_key = '_eva_gift_status' AND meta_value = 'scheduled'"
        );
    }

    /**
     * Get count of unassigned course items (pending + legacy).
     *
     * @return int
     */
    private function get_pending_bookings_count()
    {
        global $wpdb;

        // Check if HPOS is enabled.
        $is_hpos_enabled = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        if ($is_hpos_enabled) {
            // HPOS mode: join with wc_orders table.
            $count = $wpdb->get_var(
                "SELECT COUNT(DISTINCT oi.order_item_id)
                FROM {$wpdb->prefix}woocommerce_order_items AS oi
                INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_prod
                    ON oim_prod.order_item_id = oi.order_item_id AND oim_prod.meta_key = '_product_id'
                INNER JOIN {$wpdb->postmeta} AS pm_course
                    ON pm_course.post_id = oim_prod.meta_value
                    AND pm_course.meta_key = '_eva_course_enabled'
                    AND pm_course.meta_value = 'yes'
                LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_slot
                    ON oim_slot.order_item_id = oi.order_item_id AND oim_slot.meta_key = '_eva_slot_id'
                INNER JOIN {$wpdb->prefix}wc_orders AS wc_orders
                    ON wc_orders.id = oi.order_id
                    AND wc_orders.status IN ('wc-processing', 'wc-completed')
                WHERE oi.order_item_type = 'line_item'
                  AND oim_slot.order_item_id IS NULL"
            );
        } else {
            // Legacy mode: join with posts table.
            $count = $wpdb->get_var(
                "SELECT COUNT(DISTINCT oi.order_item_id)
                FROM {$wpdb->prefix}woocommerce_order_items AS oi
                INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_prod
                    ON oim_prod.order_item_id = oi.order_item_id AND oim_prod.meta_key = '_product_id'
                INNER JOIN {$wpdb->postmeta} AS pm_course
                    ON pm_course.post_id = oim_prod.meta_value
                    AND pm_course.meta_key = '_eva_course_enabled'
                    AND pm_course.meta_value = 'yes'
                LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_slot
                    ON oim_slot.order_item_id = oi.order_item_id AND oim_slot.meta_key = '_eva_slot_id'
                INNER JOIN {$wpdb->posts} AS p
                    ON p.ID = oi.order_id
                    AND p.post_type IN ('shop_order', 'shop_order_refund')
                    AND p.post_status IN ('wc-processing', 'wc-completed')
                WHERE oi.order_item_type = 'line_item'
                  AND oim_slot.order_item_id IS NULL"
            );
        }

        return absint($count);
    }

    /**
     * Get unassigned course items (pending + legacy).
     *
     * @return array
     */
    private function get_pending_bookings()
    {
        global $wpdb;

        // Get all course items without a slot assigned, plus whether they are marked as pending booking.
        $rows = $wpdb->get_results(
            "SELECT oi.order_id, oi.order_item_id, oim_pending.meta_value AS pending_value
            FROM {$wpdb->prefix}woocommerce_order_items AS oi
            INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_prod
                ON oim_prod.order_item_id = oi.order_item_id AND oim_prod.meta_key = '_product_id'
            INNER JOIN {$wpdb->postmeta} AS pm_course
                ON pm_course.post_id = oim_prod.meta_value
                AND pm_course.meta_key = '_eva_course_enabled'
                AND pm_course.meta_value = 'yes'
            LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_slot
                ON oim_slot.order_item_id = oi.order_item_id AND oim_slot.meta_key = '_eva_slot_id'
            LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS oim_pending
                ON oim_pending.order_item_id = oi.order_item_id AND oim_pending.meta_key = '_eva_pending_booking'
            WHERE oi.order_item_type = 'line_item'
              AND oim_slot.order_item_id IS NULL
            ORDER BY oi.order_id DESC"
        );

        if (empty($rows)) {
            return array();
        }

        $pending = array();

        foreach ($rows as $row) {
            $order_id = absint($row->order_id);
            $item_id  = absint($row->order_item_id);

            if (! $order_id || ! $item_id) {
                continue;
            }

            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
            }

            // Skip irrelevant statuses.
            if (in_array($order->get_status(), array('cancelled', 'refunded', 'failed', 'draft'), true)) {
                continue;
            }

            // Get item.
            $item = $order->get_item($item_id);
            if (!$item) {
                continue;
            }

            $product_id = $item->get_product_id();
            $quantity = $item->get_meta('_eva_slot_qty') ?: $item->get_quantity();
            $is_pending_booking = ('yes' === (string) $row->pending_value);

            $pending[] = array(
                'order_id'       => $order->get_id(),
                'order_date'     => $order->get_date_created() ? $order->get_date_created()->format('d/m/Y H:i') : '',
                'order_status'   => $order->get_status(),
                'customer_name'  => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                'customer_email' => $order->get_billing_email(),
                'customer_phone' => $order->get_billing_phone(),
                'item_id'        => $item_id,
                'product_id'     => $product_id,
                'product_name'   => $item->get_name(),
                'quantity'       => (int) $quantity,
                'edit_url'       => $order->get_edit_order_url(),
                'pending_booking' => $is_pending_booking,
            );
        }

        return $pending;
    }

    /**
     * Render pending bookings tab content.
     */
    public function render_pending_bookings_content()
    {
        $pending = $this->get_pending_bookings();
    ?>
        <div class="eva-pending-bookings-content">
            <p class="description">
                Qui trovi tutti i corsi acquistati senza uno slot assegnato.
                Include sia gli acquisti "Regalo / prenotazione futura" sia gli ordini "Legacy" effettuati prima dell'attivazione del plugin.
                Clicca su "Assegna data" per aprire l'ordine e assegnare lo slot dal metabox.
            </p>

            <?php if (empty($pending)) : ?>
                <div class="eva-no-pending">
                    <p><strong>Nessuna prenotazione in attesa.</strong></p>
                    <p>Tutti i corsi acquistati hanno già una data assegnata.</p>
                </div>
            <?php else : ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th>Ordine</th>
                            <th>Data ordine</th>
                            <th>Cliente</th>
                            <th>Corso</th>
                            <th>Tipo</th>
                            <th>Partecipanti</th>
                            <th>Stato ordine</th>
                            <th>Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending as $item) : ?>
                            <tr>
                                <td>
                                    <a href="<?php echo esc_url($item['edit_url']); ?>">
                                        <strong>#<?php echo esc_html($item['order_id']); ?></strong>
                                    </a>
                                </td>
                                <td><?php echo esc_html($item['order_date']); ?></td>
                                <td>
                                    <?php echo esc_html($item['customer_name']); ?>
                                    <br>
                                    <a href="mailto:<?php echo esc_attr($item['customer_email']); ?>">
                                        <?php echo esc_html($item['customer_email']); ?>
                                    </a>
                                    <?php if ($item['customer_phone']) : ?>
                                        <br>
                                        <small><?php echo esc_html($item['customer_phone']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?php echo esc_url(get_edit_post_link($item['product_id'])); ?>">
                                        <?php echo esc_html($item['product_name']); ?>
                                    </a>
                                </td>
                                <td>
                                    <?php if (! empty($item['pending_booking'])) : ?>
                                        <span class="eva-pending-tag" title="Acquistato come regalo o prenotazione futura">🎁 Regalo</span>
                                    <?php else : ?>
                                        <span class="eva-legacy-tag" title="Ordine precedente senza slot assegnato">📋 Legacy</span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo esc_html($item['quantity']); ?></strong></td>
                                <td>
                                    <span class="order-status status-<?php echo esc_attr($item['order_status']); ?>">
                                        <?php echo esc_html(wc_get_order_status_name($item['order_status'])); ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="<?php echo esc_url($item['edit_url']); ?>" class="button button-primary button-small">
                                        Assegna data
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php
    }

    /**
     * Register plugin settings.
     */
    public function register_settings()
    {
        register_setting('eva_course_bookings_settings', 'eva_course_bookings_colors', array(
            'type' => 'array',
            'sanitize_callback' => array($this, 'sanitize_color_settings'),
            'default' => self::get_default_colors(),
        ));

        register_setting('eva_course_bookings_settings', 'eva_course_bookings_settings', array(
            'type' => 'array',
            'sanitize_callback' => array($this, 'sanitize_booking_settings'),
            'default' => self::get_default_settings(),
        ));
    }

    /**
     * Get default color settings.
     *
     * @return array
     */
    public static function get_default_colors()
    {
        return array(
            'box_background'      => '#f8f9fa',
            'box_background_end'  => '#e9ecef',
            'box_border'          => '#dee2e6',
            'title_color'         => '#212529',
            'title_border'        => '#007bff',
            'label_color'         => '#495057',
            'input_border'        => '#e9ecef',
            'input_border_hover'  => '#007bff',
            'input_focus_shadow'  => 'rgba(0, 123, 255, 0.15)',
            'slot_background'     => '#ffffff',
            'slot_border'         => '#e9ecef',
            'slot_hover_border'   => '#007bff',
            'slot_selected_bg'    => '#007bff',
            'slot_selected_text'  => '#ffffff',
            'slot_time_color'     => '#212529',
            'summary_background'  => '#d4edda',
            'summary_border'      => '#c3e6cb',
            'summary_icon'        => '#28a745',
            'summary_text'        => '#155724',
            'validation_bg'       => '#fff3cd',
            'validation_border'   => '#ffc107',
            'validation_text'     => '#856404',
        );
    }

    /**
     * Get default booking settings.
     *
     * @return array
     */
    public static function get_default_settings()
    {
        return array(
            'lead_time_days' => 0,
            'no_dates_gift_message' => 'Puoi acquistare il corso anche senza scegliere una data. Se è un regalo, il destinatario potrà prenotare in seguito.',
        );
    }

    /**
     * Sanitize color settings.
     *
     * @param array $input Input values.
     * @return array Sanitized values.
     */
    public function sanitize_color_settings($input)
    {
        $defaults = self::get_default_colors();
        $output = array();

        foreach ($defaults as $key => $default) {
            if (isset($input[$key])) {
                // Sanitize hex color or rgba.
                $color = sanitize_text_field($input[$key]);
                if (preg_match('/^#[a-fA-F0-9]{6}$/', $color) || preg_match('/^rgba?\(/', $color)) {
                    $output[$key] = $color;
                } else {
                    $output[$key] = $default;
                }
            } else {
                $output[$key] = $default;
            }
        }

        return $output;
    }

    /**
     * Sanitize booking settings.
     *
     * @param array $input Input values.
     * @return array
     */
    public function sanitize_booking_settings($input)
    {
        $defaults = self::get_default_settings();
        $output = $defaults;

        if (isset($input['lead_time_days'])) {
            $output['lead_time_days'] = max(0, absint($input['lead_time_days']));
        }

        if (isset($input['no_dates_gift_message'])) {
            $output['no_dates_gift_message'] = sanitize_textarea_field($input['no_dates_gift_message']);
        }

        return $output;
    }

    /**
     * Get current color settings.
     *
     * @return array
     */
    public static function get_color_settings()
    {
        $colors = get_option('eva_course_bookings_colors', array());
        return wp_parse_args($colors, self::get_default_colors());
    }

    /**
     * Get current booking settings.
     *
     * @return array
     */
    public static function get_booking_settings()
    {
        $settings = get_option('eva_course_bookings_settings', array());
        return wp_parse_args($settings, self::get_default_settings());
    }

    /**
     * Render settings tab content.
     */
    public function render_settings_content()
    {
        $colors = self::get_color_settings();
        $settings = self::get_booking_settings();
    ?>
        <div class="eva-settings-content">
            <form method="post" action="" id="eva-settings-form">
                <?php wp_nonce_field('eva_settings_nonce', 'eva_settings_nonce'); ?>

                <h2>Regole prenotazione</h2>
                <p class="description">Imposta il numero minimo di giorni di anticipo richiesto per prenotare.</p>

                <table class="form-table">
                    <tr>
                        <th><label for="lead_time_days">Anticipo minimo (giorni)</label></th>
                        <td>
                            <input type="number" id="lead_time_days" name="settings[lead_time_days]" min="0" step="1"
                                value="<?php echo esc_attr($settings['lead_time_days']); ?>">
                            <p class="description">0 = nessun limite.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="no_dates_gift_message">Messaggio quando non ci sono date</label></th>
                        <td>
                            <textarea id="no_dates_gift_message" name="settings[no_dates_gift_message]" class="large-text" rows="3"
                                aria-describedby="no_dates_gift_message_help"><?php echo esc_textarea($settings['no_dates_gift_message']); ?></textarea>
                            <p class="description" id="no_dates_gift_message_help">Compare quando non ci sono date disponibili e il corso si può acquistare senza sceglierne una. Lascia vuoto per nascondere il messaggio.</p>
                        </td>
                    </tr>
                </table>

                <h2>Colori selettore data</h2>
                <p class="description">Personalizza i colori del box di selezione data/ora nella pagina prodotto.</p>

                <div class="eva-settings-sections">
                    <!-- Box Container -->
                    <div class="eva-settings-section">
                        <h3>Contenitore principale</h3>
                        <table class="form-table">
                            <tr>
                                <th><label for="box_background">Sfondo (inizio gradiente)</label></th>
                                <td>
                                    <input type="text" id="box_background" name="colors[box_background]"
                                        value="<?php echo esc_attr($colors['box_background']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="box_background_end">Sfondo (fine gradiente)</label></th>
                                <td>
                                    <input type="text" id="box_background_end" name="colors[box_background_end]"
                                        value="<?php echo esc_attr($colors['box_background_end']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="box_border">Bordo</label></th>
                                <td>
                                    <input type="text" id="box_border" name="colors[box_border]"
                                        value="<?php echo esc_attr($colors['box_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Title -->
                    <div class="eva-settings-section">
                        <h3>Titolo</h3>
                        <table class="form-table">
                            <tr>
                                <th><label for="title_color">Colore titolo</label></th>
                                <td>
                                    <input type="text" id="title_color" name="colors[title_color]"
                                        value="<?php echo esc_attr($colors['title_color']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="title_border">Bordo inferiore titolo</label></th>
                                <td>
                                    <input type="text" id="title_border" name="colors[title_border]"
                                        value="<?php echo esc_attr($colors['title_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Input Fields -->
                    <div class="eva-settings-section">
                        <h3>Campi input</h3>
                        <table class="form-table">
                            <tr>
                                <th><label for="label_color">Colore etichette</label></th>
                                <td>
                                    <input type="text" id="label_color" name="colors[label_color]"
                                        value="<?php echo esc_attr($colors['label_color']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="input_border">Bordo input</label></th>
                                <td>
                                    <input type="text" id="input_border" name="colors[input_border]"
                                        value="<?php echo esc_attr($colors['input_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="input_border_hover">Bordo input (hover)</label></th>
                                <td>
                                    <input type="text" id="input_border_hover" name="colors[input_border_hover]"
                                        value="<?php echo esc_attr($colors['input_border_hover']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Time Slots -->
                    <div class="eva-settings-section">
                        <h3>Slot orari</h3>
                        <table class="form-table">
                            <tr>
                                <th><label for="slot_background">Sfondo slot</label></th>
                                <td>
                                    <input type="text" id="slot_background" name="colors[slot_background]"
                                        value="<?php echo esc_attr($colors['slot_background']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="slot_border">Bordo slot</label></th>
                                <td>
                                    <input type="text" id="slot_border" name="colors[slot_border]"
                                        value="<?php echo esc_attr($colors['slot_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="slot_hover_border">Bordo slot (hover)</label></th>
                                <td>
                                    <input type="text" id="slot_hover_border" name="colors[slot_hover_border]"
                                        value="<?php echo esc_attr($colors['slot_hover_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="slot_time_color">Colore testo orario</label></th>
                                <td>
                                    <input type="text" id="slot_time_color" name="colors[slot_time_color]"
                                        value="<?php echo esc_attr($colors['slot_time_color']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="slot_selected_bg">Sfondo slot selezionato</label></th>
                                <td>
                                    <input type="text" id="slot_selected_bg" name="colors[slot_selected_bg]"
                                        value="<?php echo esc_attr($colors['slot_selected_bg']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="slot_selected_text">Testo slot selezionato</label></th>
                                <td>
                                    <input type="text" id="slot_selected_text" name="colors[slot_selected_text]"
                                        value="<?php echo esc_attr($colors['slot_selected_text']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Summary -->
                    <div class="eva-settings-section">
                        <h3>Riepilogo selezione</h3>
                        <table class="form-table">
                            <tr>
                                <th><label for="summary_background">Sfondo</label></th>
                                <td>
                                    <input type="text" id="summary_background" name="colors[summary_background]"
                                        value="<?php echo esc_attr($colors['summary_background']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="summary_border">Bordo</label></th>
                                <td>
                                    <input type="text" id="summary_border" name="colors[summary_border]"
                                        value="<?php echo esc_attr($colors['summary_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="summary_icon">Colore icona</label></th>
                                <td>
                                    <input type="text" id="summary_icon" name="colors[summary_icon]"
                                        value="<?php echo esc_attr($colors['summary_icon']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="summary_text">Colore testo</label></th>
                                <td>
                                    <input type="text" id="summary_text" name="colors[summary_text]"
                                        value="<?php echo esc_attr($colors['summary_text']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Validation Message -->
                    <div class="eva-settings-section">
                        <h3>Messaggio di validazione</h3>
                        <table class="form-table">
                            <tr>
                                <th><label for="validation_bg">Sfondo</label></th>
                                <td>
                                    <input type="text" id="validation_bg" name="colors[validation_bg]"
                                        value="<?php echo esc_attr($colors['validation_bg']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="validation_border">Bordo</label></th>
                                <td>
                                    <input type="text" id="validation_border" name="colors[validation_border]"
                                        value="<?php echo esc_attr($colors['validation_border']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                            <tr>
                                <th><label for="validation_text">Colore testo</label></th>
                                <td>
                                    <input type="text" id="validation_text" name="colors[validation_text]"
                                        value="<?php echo esc_attr($colors['validation_text']); ?>" class="eva-color-picker">
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <p class="submit">
                    <button type="submit" class="button button-primary" id="eva-save-settings">Salva impostazioni</button>
                    <button type="button" class="button" id="eva-reset-colors">Ripristina predefiniti</button>
                </p>
            </form>
        </div>

        <script>
            jQuery(document).ready(function($) {
                // Initialize color pickers.
                $('.eva-color-picker').wpColorPicker();

                // Save settings via AJAX.
                $('#eva-settings-form').on('submit', function(e) {
                    e.preventDefault();

                    var formData = $(this).serialize();
                    formData += '&action=eva_admin_save_settings';
                    formData += '&nonce=' + evaAdminData.nonce;

                    $('#eva-save-settings').prop('disabled', true).text('Salvataggio...');

                    $.ajax({
                        url: evaAdminData.ajaxUrl,
                        type: 'POST',
                        data: formData,
                        success: function(response) {
                            if (response.success) {
                                alert(response.data.message);
                            } else {
                                alert('Errore: ' + response.data.message);
                            }
                        },
                        error: function() {
                            alert('Errore di comunicazione con il server.');
                        },
                        complete: function() {
                            $('#eva-save-settings').prop('disabled', false).text('Salva impostazioni');
                        }
                    });
                });

                // Reset to defaults.
                $('#eva-reset-colors').on('click', function() {
                    if (!confirm('Sei sicuro di voler ripristinare i colori predefiniti?')) {
                        return;
                    }

                    var defaults = <?php echo wp_json_encode(self::get_default_colors()); ?>;

                    $.each(defaults, function(key, value) {
                        var $input = $('input[name="colors[' + key + ']"]');
                        $input.val(value);
                        $input.wpColorPicker('color', value);
                    });
                });
            });
        </script>
    <?php
    }

    /**
     * AJAX: Save settings.
     */
    public function ajax_save_settings()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $colors = isset($_POST['colors']) ? (array) $_POST['colors'] : array();
        $sanitized_colors = $this->sanitize_color_settings($colors);
        update_option('eva_course_bookings_colors', $sanitized_colors);

        $settings = isset($_POST['settings']) ? wp_unslash((array) $_POST['settings']) : array();
        $sanitized_settings = $this->sanitize_booking_settings($settings);
        update_option('eva_course_bookings_settings', $sanitized_settings);

        wp_send_json_success(array('message' => 'Impostazioni salvate con successo.'));
    }

    /**
     * AJAX: Create slot.
     */
    public function ajax_create_slot()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        foreach (array('product_id', 'date', 'time', 'capacity') as $field) {
            if (! isset($_POST[$field]) || ! is_scalar($_POST[$field])) {
                wp_send_json_error(array('message' => 'Compila tutti i campi obbligatori.'));
            }
        }
        if (isset($_POST['end_time']) && ! is_scalar($_POST['end_time'])) {
            wp_send_json_error(array('message' => 'Ora di fine non valida.'));
        }

        $product_id = filter_var($_POST['product_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        $capacity = filter_var($_POST['capacity'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if (! $product_id || 'product' !== get_post_type($product_id) || ! Plugin::is_course_enabled($product_id)) {
            wp_send_json_error(array('message' => 'Scegli un prodotto abilitato come corso.'));
        }
        if (! $capacity) {
            wp_send_json_error(array('message' => 'La capacità deve essere un numero intero maggiore di zero.'));
        }

        $date = sanitize_text_field(wp_unslash($_POST['date']));
        $time = sanitize_text_field(wp_unslash($_POST['time']));
        $end_time = isset($_POST['end_time']) ? sanitize_text_field(wp_unslash($_POST['end_time'])) : '';
        if (! preg_match('/^[0-9]{2}\/[0-9]{2}\/[0-9]{4}$/', $date) ||
            ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time) ||
            ('' !== $end_time && ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end_time))) {
            wp_send_json_error(array('message' => 'Data o ora non valida.'));
        }
        $start = \DateTimeImmutable::createFromFormat('!d/m/Y H:i', $date . ' ' . $time, wp_timezone());
        if (! $start || $start->format('d/m/Y H:i') !== $date . ' ' . $time) {
            wp_send_json_error(array('message' => 'Data o ora non valida.'));
        }
        $start_datetime = $start->format('Y-m-d H:i:s');
        $end_datetime = '' === $end_time ? '' : $start->format('Y-m-d') . ' ' . $end_time . ':00';
        if ('' !== $end_datetime) {
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $end_datetime, wp_timezone());
            if (! $end || $end->format('Y-m-d H:i:s') !== $end_datetime) {
                wp_send_json_error(array('message' => 'Ora di fine non valida.'));
            }
        }
        if ($start_datetime < current_time('mysql') || ('' !== $end_datetime && $end_datetime <= $start_datetime)) {
            wp_send_json_error(array('message' => 'La data deve essere futura e la fine deve seguire l’inizio.'));
        }

        $slot_id = $this->slot_repository->create_slot(
            array(
                'product_id'     => $product_id,
                'start_datetime' => $start_datetime,
                'end_datetime'   => $end_datetime,
                'capacity'       => $capacity,
            )
        );

        if (is_wp_error($slot_id)) {
            wp_send_json_error(array('message' => $slot_id->get_error_message()));
        }

        $slot = $this->slot_repository->get_slot($slot_id);

        ob_start();
        $this->render_slot_row($slot);
        $html = ob_get_clean();

        wp_send_json_success(
            array(
                'message' => 'Slot creato con successo.',
                'slot'    => $slot,
                'html'    => $html,
            )
        );
    }

    /**
     * AJAX: Update slot.
     */
    public function ajax_update_slot()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        foreach (array('slot_id', 'date', 'time', 'end_time', 'capacity') as $field) {
            if (! isset($_POST[$field]) || ! is_scalar($_POST[$field])) {
                wp_send_json_error(array('message' => 'Dati slot non validi.'));
            }
        }
        $slot_id = filter_var($_POST['slot_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        $date = sanitize_text_field(wp_unslash($_POST['date']));
        $time = sanitize_text_field(wp_unslash($_POST['time']));
        $end_time = sanitize_text_field(wp_unslash($_POST['end_time']));
        if (! $slot_id || ! preg_match('/^([0-9]{2})\/([0-9]{2})\/([0-9]{4})$/', $date, $parts) ||
            ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time) ||
            ('' !== $end_time && ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end_time))) {
            wp_send_json_error(array('message' => 'Data o ora non valida.'));
        }
        $day = $parts[3] . '-' . $parts[2] . '-' . $parts[1];
        $data = array(
            'start_datetime' => $day . ' ' . $time . ':00',
            'end_datetime' => '' === $end_time ? '' : $day . ' ' . $end_time . ':00',
            'capacity' => $_POST['capacity'],
        );

        $result = $this->slot_repository->update_slot($slot_id, $data);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        $slot = $this->slot_repository->get_slot($slot_id);

        ob_start();
        $this->render_slot_row($slot);
        $html = ob_get_clean();

        wp_send_json_success(
            array(
                'message' => 'Slot aggiornato con successo.',
                'slot'    => $slot,
                'html'    => $html,
            )
        );
    }

    /**
     * AJAX: Delete slot.
     */
    public function ajax_delete_slot()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $slot_id = isset($_POST['slot_id']) ? absint($_POST['slot_id']) : 0;

        if (! $slot_id) {
            wp_send_json_error(array('message' => 'ID slot non valido.'));
        }

        $result = $this->slot_repository->delete_slot($slot_id);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        wp_send_json_success(array('message' => 'Slot eliminato con successo.'));
    }

    /**
     * AJAX: Toggle slot status.
     */
    public function ajax_toggle_slot_status()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $slot_id = isset($_POST['slot_id']) && is_scalar($_POST['slot_id']) ? filter_var($_POST['slot_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) : false;
        $slot = $slot_id ? $this->slot_repository->get_slot($slot_id) : null;
        if (! $slot) {
            wp_send_json_error(array('message' => 'ID slot non valido.'));
        }

        $new_status = 'open' === $slot['status'] ? 'closed' : 'open';

        $result = $this->slot_repository->update_slot($slot_id, array('status' => $new_status));

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        $slot = $this->slot_repository->get_slot($slot_id);

        ob_start();
        $this->render_slot_row($slot);
        $html = ob_get_clean();

        wp_send_json_success(
            array(
                'message'    => 'Stato slot aggiornato.',
                'new_status' => $new_status,
                'slot'       => $slot,
                'html'       => $html,
            )
        );
    }

    /**
     * AJAX: Bulk enable course booking.
     */
    public function ajax_bulk_enable()
    {
        check_ajax_referer('eva_bulk_enable', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $product_ids = isset($_POST['product_ids']) ? array_map('absint', (array) $_POST['product_ids']) : array();

        if (empty($product_ids)) {
            wp_send_json_error(array('message' => 'Nessun prodotto selezionato.'));
        }

        // First, disable all products.
        $all_products = get_posts(
            array(
                'post_type'      => 'product',
                'posts_per_page' => -1,
                'post_status'    => 'publish',
                'fields'         => 'ids',
            )
        );

        foreach ($all_products as $product_id) {
            if (in_array($product_id, $product_ids, true)) {
                update_post_meta($product_id, '_eva_course_enabled', 'yes');
            } else {
                update_post_meta($product_id, '_eva_course_enabled', 'no');
            }
        }

        wp_send_json_success(
            array(
                'message' => sprintf('%d prodotti aggiornati.', count($product_ids)),
            )
        );
    }

    /**
     * Add self-test page.
     */
    public function add_selftest_page()
    {
        add_submenu_page(
            'woocommerce',
            'Eva Course - Self Test',
            'Eva Self Test',
            'manage_woocommerce',
            'eva-course-selftest',
            array($this, 'render_selftest_page')
        );
    }

    /**
     * Render self-test page.
     */
    public function render_selftest_page()
    {
        $tests = array();

        // Test 1: CPT registered.
        $tests['cpt_registered'] = array(
            'name'   => 'Custom Post Type registrato',
            'passed' => Slot_Repository::is_cpt_registered(),
        );

        // Test 2: Can create a slot (dry run with a test product).
        $test_product = get_posts(
            array(
                'post_type'      => 'product',
                'posts_per_page' => 1,
                'post_status'    => 'publish',
            )
        );

        if (! empty($test_product)) {
            $tests['create_slot'] = array(
                'name'   => 'Creazione slot possibile',
                'passed' => true,
                'note'   => 'Prodotto di test disponibile: ' . $test_product[0]->post_title,
            );
        } else {
            $tests['create_slot'] = array(
                'name'   => 'Creazione slot possibile',
                'passed' => false,
                'note'   => 'Nessun prodotto disponibile per il test',
            );
        }

        // Test 3: Atomic query syntax.
        $tests['atomic_query'] = array(
            'name'   => 'Query atomica funzionante',
            'passed' => Slot_Repository::test_atomic_query(),
        );

        // Test 4: WooCommerce active.
        $tests['woocommerce'] = array(
            'name'   => 'WooCommerce attivo',
            'passed' => class_exists('WooCommerce'),
        );

    ?>
        <div class="wrap">
            <h1>Eva Course Bookings - Self Test</h1>
            <p>Questa pagina verifica che il plugin sia configurato correttamente.</p>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Test</th>
                        <th>Risultato</th>
                        <th>Note</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tests as $key => $test) : ?>
                        <tr>
                            <td><?php echo esc_html($test['name']); ?></td>
                            <td>
                                <?php if ($test['passed']) : ?>
                                    <span style="color: green;">✓ Passato</span>
                                <?php else : ?>
                                    <span style="color: red;">✗ Fallito</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo isset($test['note']) ? esc_html($test['note']) : '-'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <h2>Informazioni Sistema</h2>
            <table class="wp-list-table widefat fixed striped">
                <tbody>
                    <tr>
                        <th>Versione Plugin</th>
                        <td><?php echo esc_html(EVA_COURSE_BOOKINGS_VERSION); ?></td>
                    </tr>
                    <tr>
                        <th>Versione WordPress</th>
                        <td><?php echo esc_html(get_bloginfo('version')); ?></td>
                    </tr>
                    <tr>
                        <th>Versione WooCommerce</th>
                        <td><?php echo esc_html(defined('WC_VERSION') ? WC_VERSION : 'N/A'); ?></td>
                    </tr>
                    <tr>
                        <th>Versione PHP</th>
                        <td><?php echo esc_html(PHP_VERSION); ?></td>
                    </tr>
                    <tr>
                        <th>Fuso Orario</th>
                        <td><?php echo esc_html(wp_timezone_string()); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    <?php
    }

    /**
     * Add metabox to order edit screen for manual slot assignment.
     */
    public function add_order_slots_metabox()
    {
        // For legacy orders (post type).
        add_meta_box(
            'eva_order_slots',
            'Assegna slot corso',
            array($this, 'render_order_slots_metabox'),
            'shop_order',
            'normal',
            'default'
        );

        // For HPOS orders.
        add_meta_box(
            'eva_order_slots',
            'Assegna slot corso',
            array($this, 'render_order_slots_metabox'),
            'woocommerce_page_wc-orders',
            'normal',
            'default'
        );
    }

    /**
     * Render order slots metabox.
     *
     * @param WP_Post|WC_Order $post_or_order Post object or Order object.
     */
    public function render_order_slots_metabox($post_or_order)
    {
        // Get order object.
        if ($post_or_order instanceof \WP_Post) {
            $order = wc_get_order($post_or_order->ID);
        } else {
            $order = $post_or_order;
        }

        if (! $order) {
            echo '<p>Ordine non trovato.</p>';
            return;
        }

        // Find items that are course products but don't have a slot assigned.
        $items_needing_slots = array();
        $items_with_slots    = array();

        foreach ($order->get_items() as $item_id => $item) {
            $product_id = $item->get_product_id();

            // Check if this product is a course.
            if (! Plugin::is_course_enabled($product_id)) {
                continue;
            }

            $slot_id = $item->get_meta('_eva_slot_id');

            if ($slot_id) {
                // Has a slot assigned.
                $slot = $this->slot_repository->get_slot((int) $slot_id);
                $items_with_slots[] = array(
                    'item_id'    => $item_id,
                    'item'       => $item,
                    'product_id' => $product_id,
                    'slot_id'    => $slot_id,
                    'slot'       => $slot,
                    'reserved'   => $item->get_meta('_eva_seats_reserved'),
                );
            } else {
                // Needs a slot.
                $is_pending = 'yes' === $item->get_meta('_eva_pending_booking');
                $items_needing_slots[] = array(
                    'item_id'         => $item_id,
                    'item'            => $item,
                    'product_id'      => $product_id,
                    'pending_booking' => $is_pending,
                );
            }
        }

        // If no course items, hide the metabox content.
        if (empty($items_needing_slots) && empty($items_with_slots)) {
            echo '<p>Nessun prodotto corso in questo ordine.</p>';
            return;
        }

        wp_nonce_field('eva_order_slots', 'eva_order_slots_nonce');
    ?>
        <div class="eva-order-slots" data-order-id="<?php echo esc_attr($order->get_id()); ?>">

            <?php if (! empty($items_with_slots)) : ?>
                <h4>Prodotti con slot assegnato</h4>
                <table class="wp-list-table widefat fixed striped" id="eva-items-with-slots">
                    <thead>
                        <tr>
                            <th>Prodotto</th>
                            <th>Quantità</th>
                            <th>Data/Ora slot</th>
                            <th>Stato prenotazione</th>
                            <th>Azioni</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items_with_slots as $data) : ?>
                            <?php
                            $available_slots = $this->slot_repository->get_slots_for_product($data['product_id'], 'open', false);
                            ?>
                            <tr data-item-id="<?php echo esc_attr($data['item_id']); ?>"
                                data-product-id="<?php echo esc_attr($data['product_id']); ?>"
                                data-current-slot-id="<?php echo esc_attr($data['slot_id']); ?>"
                                data-quantity="<?php echo esc_attr($data['item']->get_meta('_eva_slot_qty') ?: $data['item']->get_quantity()); ?>">
                                <td><?php echo esc_html($data['item']->get_name()); ?></td>
                                <td><?php echo esc_html($data['item']->get_meta('_eva_slot_qty') ?: $data['item']->get_quantity()); ?></td>
                                <td class="eva-slot-display">
                                    <?php
                                    if ($data['slot']) {
                                        echo esc_html(Plugin::format_datetime_italian($data['slot']['start_datetime']));
                                        if ($data['slot']['end_datetime']) {
                                            $end_dt = \DateTime::createFromFormat('Y-m-d H:i:s', $data['slot']['end_datetime']);
                                            if ($end_dt) {
                                                echo ' - ' . esc_html($end_dt->format('H:i'));
                                            }
                                        }
                                    } else {
                                        echo '<span style="color: red;">Slot non trovato (ID: ' . esc_html($data['slot_id']) . ')</span>';
                                    }
                                    ?>
                                    <!-- Hidden select for changing slot -->
                                    <div class="eva-change-slot-select" style="display: none; margin-top: 10px;">
                                        <select class="eva-new-slot-select">
                                            <option value="">-- Seleziona nuovo slot --</option>
                                            <?php foreach ($available_slots as $slot) : ?>
                                                <?php
                                                if ((int) $slot['id'] === (int) $data['slot_id']) continue; // Skip current slot
                                                $start_dt = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime']);
                                                $label = $start_dt ? $start_dt->format('d/m/Y H:i') : $slot['start_datetime'];
                                                $label .= ' (Disponibili: ' . $slot['remaining'] . '/' . $slot['capacity'] . ')';
                                                ?>
                                                <option value="<?php echo esc_attr($slot['id']); ?>"
                                                    data-remaining="<?php echo esc_attr($slot['remaining']); ?>"
                                                    data-start="<?php echo esc_attr($slot['start_datetime']); ?>"
                                                    data-end="<?php echo esc_attr($slot['end_datetime']); ?>">
                                                    <?php echo esc_html($label); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div style="margin-top: 5px;">
                                            <button type="button" class="button button-small eva-confirm-change-btn">Conferma</button>
                                            <button type="button" class="button button-small eva-cancel-change-btn">Annulla</button>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if ('yes' === $data['reserved']) : ?>
                                        <span style="color: green;">✓ Posti riservati</span>
                                    <?php else : ?>
                                        <span style="color: orange;">⚠ Posti non riservati</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (! $this->can_move_reservation($order, $data['item'], $data['slot'])) : ?>
                                        <span class="description">Prenotazione non spostabile</span>
                                    <?php elseif (count($available_slots) > 1 || (count($available_slots) === 1 && (int) $available_slots[0]['id'] !== (int) $data['slot_id'])) : ?>
                                        <button type="button" class="button button-small eva-change-slot-btn">Modifica</button>
                                    <?php else : ?>
                                        <span class="description">Nessun altro slot</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php if (! empty($items_needing_slots)) : ?>
                <h4>Prodotti da assegnare</h4>
                <p class="description">Questi prodotti sono corsi ma non hanno ancora uno slot assegnato. Seleziona uno slot per ogni prodotto.</p>

                <table class="wp-list-table widefat fixed striped" id="eva-items-needing-slots">
                    <thead>
                        <tr>
                            <th>Prodotto</th>
                            <th>Quantità</th>
                            <th>Tipo</th>
                            <th>Seleziona slot</th>
                            <th>Azione</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items_needing_slots as $data) : ?>
                            <?php
                            $slots = $this->slot_repository->get_slots_for_product($data['product_id'], 'open', false);
                            ?>
                            <tr data-item-id="<?php echo esc_attr($data['item_id']); ?>" data-product-id="<?php echo esc_attr($data['product_id']); ?>">
                                <td><?php echo esc_html($data['item']->get_name()); ?></td>
                                <td><?php echo esc_html($data['item']->get_quantity()); ?></td>
                                <td>
                                    <?php if (! empty($data['pending_booking'])) : ?>
                                        <span class="eva-pending-tag" title="Acquistato come regalo o prenotazione futura">🎁 Regalo</span>
                                    <?php else : ?>
                                        <span class="eva-legacy-tag" title="Ordine esistente senza slot">📋 Legacy</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (empty($slots)) : ?>
                                        <span style="color: orange;">Nessuno slot disponibile. <a href="<?php echo esc_url(get_edit_post_link($data['product_id'])); ?>">Crea slot</a></span>
                                    <?php else : ?>
                                        <select class="eva-slot-select" name="eva_slot_<?php echo esc_attr($data['item_id']); ?>">
                                            <option value="">-- Seleziona slot --</option>
                                            <?php foreach ($slots as $slot) : ?>
                                                <?php
                                                $start_dt = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime']);
                                                $label = $start_dt ? $start_dt->format('d/m/Y H:i') : $slot['start_datetime'];
                                                $label .= ' (Disponibili: ' . $slot['remaining'] . '/' . $slot['capacity'] . ')';
                                                ?>
                                                <option value="<?php echo esc_attr($slot['id']); ?>"
                                                    data-remaining="<?php echo esc_attr($slot['remaining']); ?>"
                                                    data-start="<?php echo esc_attr($slot['start_datetime']); ?>"
                                                    data-end="<?php echo esc_attr($slot['end_datetime']); ?>">
                                                    <?php echo esc_html($label); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (! empty($slots)) : ?>
                                        <button type="button" class="button eva-assign-slot-btn" disabled>Assegna slot</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else : ?>
                <p style="color: green;">✓ Tutti i prodotti corso hanno uno slot assegnato.</p>
            <?php endif; ?>
        </div>

        <script>
            jQuery(document).ready(function($) {
                // Enable/disable assign button based on selection.
                $('.eva-slot-select').on('change', function() {
                    var $row = $(this).closest('tr');
                    var $btn = $row.find('.eva-assign-slot-btn');
                    var slotId = $(this).val();

                    if (slotId) {
                        $btn.prop('disabled', false);
                    } else {
                        $btn.prop('disabled', true);
                    }
                });

                // Assign slot button click.
                $('.eva-assign-slot-btn').on('click', function() {
                    var $btn = $(this);
                    var $row = $btn.closest('tr');
                    var itemId = $row.data('item-id');
                    var orderId = $('.eva-order-slots').data('order-id');
                    var $select = $row.find('.eva-slot-select');
                    var slotId = $select.val();
                    var slotStart = $select.find(':selected').data('start');
                    var slotEnd = $select.find(':selected').data('end') || '';

                    if (!slotId) {
                        alert('Seleziona uno slot.');
                        return;
                    }

                    $btn.prop('disabled', true).text('Assegnazione...');

                    $.ajax({
                        url: evaAdminData.ajaxUrl,
                        type: 'POST',
                        data: {
                            action: 'eva_admin_assign_slot',
                            nonce: evaAdminData.nonce,
                            order_id: orderId,
                            item_id: itemId,
                            slot_id: slotId,
                            slot_start: slotStart,
                            slot_end: slotEnd
                        },
                        success: function(response) {
                            if (response.success) {
                                alert(response.data.message);
                                location.reload();
                            } else {
                                alert('Errore: ' + response.data.message);
                                $btn.prop('disabled', false).text('Assegna slot');
                            }
                        },
                        error: function() {
                            alert('Errore di comunicazione con il server.');
                            $btn.prop('disabled', false).text('Assegna slot');
                        }
                    });
                });

                // Change slot button click - show the select dropdown.
                $('.eva-change-slot-btn').on('click', function() {
                    var $row = $(this).closest('tr');
                    $row.find('.eva-change-slot-select').show();
                    $(this).hide();
                });

                // Cancel change button.
                $('.eva-cancel-change-btn').on('click', function() {
                    var $row = $(this).closest('tr');
                    $row.find('.eva-change-slot-select').hide();
                    $row.find('.eva-new-slot-select').val('');
                    $row.find('.eva-change-slot-btn').show();
                });

                // Confirm change slot button.
                $('.eva-confirm-change-btn').on('click', function() {
                    var $btn = $(this);
                    var $row = $btn.closest('tr');
                    var itemId = $row.data('item-id');
                    var orderId = $('.eva-order-slots').data('order-id');
                    var currentSlotId = $row.data('current-slot-id');
                    var quantity = $row.data('quantity');
                    var $select = $row.find('.eva-new-slot-select');
                    var newSlotId = $select.val();
                    var newSlotStart = $select.find(':selected').data('start');
                    var newSlotEnd = $select.find(':selected').data('end') || '';
                    var newSlotRemaining = parseInt($select.find(':selected').data('remaining')) || 0;

                    if (!newSlotId) {
                        alert('Seleziona un nuovo slot.');
                        return;
                    }

                    // Check if there's enough capacity in the new slot.
                    if (newSlotRemaining < quantity) {
                        alert('Capacità insufficiente nel nuovo slot. Posti richiesti: ' + quantity + ', disponibili: ' + newSlotRemaining);
                        return;
                    }

                    if (!confirm('Sei sicuro di voler cambiare lo slot? I posti del vecchio slot saranno liberati.')) {
                        return;
                    }

                    $btn.prop('disabled', true).text('Modifica...');
                    $row.find('.eva-cancel-change-btn').prop('disabled', true);

                    $.ajax({
                        url: evaAdminData.ajaxUrl,
                        type: 'POST',
                        data: {
                            action: 'eva_admin_change_slot',
                            nonce: evaAdminData.nonce,
                            order_id: orderId,
                            item_id: itemId,
                            old_slot_id: currentSlotId,
                            new_slot_id: newSlotId,
                            slot_start: newSlotStart,
                            slot_end: newSlotEnd
                        },
                        success: function(response) {
                            if (response.success) {
                                alert(response.data.message);
                                location.reload();
                            } else {
                                alert('Errore: ' + response.data.message);
                                $btn.prop('disabled', false).text('Conferma');
                                $row.find('.eva-cancel-change-btn').prop('disabled', false);
                            }
                        },
                        error: function() {
                            alert('Errore di comunicazione con il server.');
                            $btn.prop('disabled', false).text('Conferma');
                            $row.find('.eva-cancel-change-btn').prop('disabled', false);
                        }
                    });
                });
            });
        </script>
<?php
    }

    /**
     * AJAX: Assign slot to order item.
     */
    public function ajax_assign_slot_to_order_item()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $order_id   = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $item_id    = isset($_POST['item_id']) ? absint($_POST['item_id']) : 0;
        $slot_id    = isset($_POST['slot_id']) ? absint($_POST['slot_id']) : 0;
        $slot_start = isset($_POST['slot_start']) ? sanitize_text_field(wp_unslash($_POST['slot_start'])) : '';
        $slot_end   = isset($_POST['slot_end']) ? sanitize_text_field(wp_unslash($_POST['slot_end'])) : '';

        if (! $order_id || ! $item_id || ! $slot_id) {
            wp_send_json_error(array('message' => 'Dati mancanti.'));
        }

        $order = wc_get_order($order_id);
        if (! $order) {
            wp_send_json_error(array('message' => 'Ordine non trovato.'));
        }

        // Get the order item.
        $item = $order->get_item($item_id);
        if (! $item) {
            wp_send_json_error(array('message' => 'Articolo non trovato.'));
        }

        // Check if slot exists and has capacity.
        $slot = $this->slot_repository->get_slot($slot_id);
        if (! $slot) {
            wp_send_json_error(array('message' => 'Slot non trovato.'));
        }

        $quantity = $item->get_quantity();

        // Check capacity.
        if ($slot['remaining'] < $quantity) {
            wp_send_json_error(array(
                'message' => sprintf(
                    'Capacità insufficiente. Posti richiesti: %d, disponibili: %d.',
                    $quantity,
                    $slot['remaining']
                )
            ));
        }

        // Try to reserve seats.
        $reserved = $this->slot_repository->reserve_seats($slot_id, $quantity);

        if (! $reserved) {
            wp_send_json_error(array('message' => 'Impossibile riservare i posti. Capacità esaurita.'));
        }

        // Update order item meta.
        $item->update_meta_data('_eva_slot_id', $slot_id);
        $item->update_meta_data('_eva_slot_start', $slot_start);
        $item->update_meta_data('_eva_slot_end', $slot_end);
        $item->update_meta_data('_eva_slot_qty', $quantity);
        $item->update_meta_data('_eva_seats_reserved', 'yes');

        // Remove pending booking flag if it was set.
        $item->delete_meta_data('_eva_pending_booking');
        $item->save_meta_data();

        // Update order meta with aggregate info.
        $slot_info = $order->get_meta('_eva_slot_info') ?: array();
        $slot_info[] = array(
            'product'  => $item->get_name(),
            'slot_id'  => $slot_id,
            'start'    => $slot_start,
            'end'      => $slot_end,
            'quantity' => $quantity,
        );
        $order->update_meta_data('_eva_slot_info', $slot_info);
        $order->save();

        // Add order note.
        $order->add_order_note(
            sprintf(
                'Slot corso assegnato manualmente: %s - %s (%d posti)',
                $item->get_name(),
                Plugin::format_datetime_italian($slot_start),
                $quantity
            )
        );

        Slot_Repository::log(sprintf(
            'Manual slot assignment: Order %d, Item %d, Slot %d, Qty %d',
            $order_id,
            $item_id,
            $slot_id,
            $quantity
        ));

        wp_send_json_success(array(
            'message' => sprintf(
                'Slot assegnato con successo! %d posti riservati.',
                $quantity
            )
        ));
    }

    /**
     * AJAX: Get available slots for a product.
     */
    public function ajax_get_product_slots()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $product_id = isset($_POST['product_id']) && is_scalar($_POST['product_id']) ? filter_var($_POST['product_id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) : false;

        if (! $product_id) {
            wp_send_json_error(array('message' => 'ID prodotto non valido.'));
        }

        $slots = $this->slot_repository->get_slots_for_product($product_id, 'open', false);

        $formatted = array();
        foreach ($slots as $slot) {
            $start_dt = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime'], wp_timezone());
            $label = $start_dt ? $start_dt->format('d/m/Y H:i') : $slot['start_datetime'];
            if ($slot['end_datetime']) {
                $label .= ' – ' . substr($slot['end_datetime'], 11, 5);
            }
            $label .= ' (Disponibili: ' . $slot['remaining'] . '/' . $slot['capacity'] . ')';

            $formatted[] = array(
                'id'        => $slot['id'],
                'label'     => $label,
                'remaining' => $slot['remaining'],
                'start'     => $slot['start_datetime'],
                'end'       => $slot['end_datetime'],
            );
        }

        wp_send_json_success(array('slots' => $formatted));
    }

    /**
     * AJAX: Change slot for an order item.
     * Releases seats from old slot and reserves in new slot.
     */
    public function ajax_change_order_item_slot()
    {
        global $wpdb;

        check_ajax_referer('eva_admin_nonce', 'nonce');
        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }
        $ids = array();
        foreach (array('order_id', 'item_id', 'old_slot_id', 'new_slot_id') as $field) {
            $ids[$field] = isset($_POST[$field]) && is_scalar($_POST[$field]) ? filter_var($_POST[$field], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) : false;
            if (! $ids[$field]) {
                wp_send_json_error(array('message' => 'Dati prenotazione non validi.'));
            }
        }
        $order_id = $ids['order_id'];
        $item_id = $ids['item_id'];
        $old_slot_id = $ids['old_slot_id'];
        $new_slot_id = $ids['new_slot_id'];

        wc_transaction_query('start', true);
        try {
            // Serialize moves and status changes before reading the reservation.
            $hpos = class_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
            $order_table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
            $locked_order = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$order_table} WHERE id = %d FOR UPDATE", $order_id));
            if (! $locked_order || $wpdb->last_error) {
                throw new \RuntimeException('Ordine non disponibile. Ricarica i dettagli e riprova.');
            }
            $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d ORDER BY meta_id FOR UPDATE", $item_id));
            if ($wpdb->last_error) {
                throw new \RuntimeException('Prenotazione non disponibile. Riprova.');
            }
            $order = wc_get_order($order_id);
            $item = $order ? $order->get_item($item_id) : false;
            if (! $item instanceof \WC_Order_Item_Product) {
                throw new \RuntimeException('Prenotazione non trovata in questo ordine.');
            }
            $item->read_meta_data(true);
            if ((int) $item->get_meta('_eva_slot_id') !== $old_slot_id || $old_slot_id === $new_slot_id) {
                throw new \RuntimeException('La prenotazione è già cambiata o lo slot è quello attuale. Ricarica i dettagli.');
            }
            $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id IN (%d, %d) ORDER BY post_id, meta_id FOR UPDATE", $old_slot_id, $new_slot_id));
            if ($wpdb->last_error) {
                throw new \RuntimeException('Slot non disponibili. Riprova.');
            }
            wp_cache_delete($old_slot_id, 'post_meta');
            wp_cache_delete($new_slot_id, 'post_meta');
            $old_slot = $this->slot_repository->get_slot($old_slot_id);
            $new_slot = $this->slot_repository->get_slot($new_slot_id);
            if (! $this->can_move_reservation($order, $item, $old_slot)) {
                throw new \RuntimeException('Puoi spostare solo prenotazioni attive con posti riservati su slot futuri.');
            }
            if (! $new_slot || (int) $new_slot['product_id'] !== $item->get_product_id() || 'open' !== $new_slot['status'] || $new_slot['start_datetime'] < current_time('mysql')) {
                throw new \RuntimeException('Scegli uno slot futuro aperto dello stesso corso.');
            }
            $quantity = filter_var($item->get_meta('_eva_slot_qty') ?: $item->get_quantity(), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            if (false === $quantity || $old_slot['booked'] < $quantity) {
                throw new \RuntimeException('I posti riservati non corrispondono alla prenotazione. Verifica l’ordine.');
            }
            if ($new_slot['remaining'] < $quantity || ! $this->slot_repository->reserve_seats($new_slot_id, $quantity)) {
                throw new \RuntimeException('Posti insufficienti nel nuovo slot. Scegli un altro orario.');
            }
            if (! $this->slot_repository->release_seats($old_slot_id, $quantity)) {
                throw new \RuntimeException('Impossibile liberare i posti dello slot attuale. Riprova.');
            }
            $item->update_meta_data('_eva_slot_id', $new_slot_id);
            $item->update_meta_data('_eva_slot_start', $new_slot['start_datetime']);
            $item->update_meta_data('_eva_slot_end', $new_slot['end_datetime']);
            $item->update_meta_data('_eva_slot_qty', $quantity);
            $item->save_meta_data();
            $item->read_meta_data(true);
            if ((int) $item->get_meta('_eva_slot_id') !== $new_slot_id || $item->get_meta('_eva_slot_start') !== $new_slot['start_datetime'] || $item->get_meta('_eva_slot_end') !== $new_slot['end_datetime']) {
                throw new \RuntimeException('Impossibile aggiornare la prenotazione. Nessuno spostamento applicato.');
            }
            $summary = Plugin::get_instance()->woo_integration->get_slot_info_for_order($order);
            $order->update_meta_data('_eva_slot_info', $summary);
            $order->save();
            $order->read_meta_data(true);
            if ($order->get_meta('_eva_slot_info') !== $summary) {
                throw new \RuntimeException('Impossibile aggiornare il riepilogo ordine. Nessuno spostamento applicato.');
            }
            $note = $order->add_order_note(sprintf(
                'Prenotazione corso spostata: %s - Da: %s → A: %s (%d posti). Nessuna email automatica.',
                $item->get_name(), Plugin::format_datetime_italian($old_slot['start_datetime']),
                Plugin::format_datetime_italian($new_slot['start_datetime']), $quantity
            ));
            if (! $note || is_wp_error($note)) {
                throw new \RuntimeException('Impossibile registrare lo spostamento. Riprova.');
            }
            wc_transaction_query('commit', true);
        } catch (\Throwable $error) {
            wc_transaction_query('rollback', true);
            wp_cache_delete($old_slot_id, 'post_meta');
            wp_cache_delete($new_slot_id, 'post_meta');
            \WC_Cache_Helper::invalidate_cache_group('order-items');
            \WC_Cache_Helper::invalidate_cache_group('orders');
            Slot_Repository::log('Reservation move failed: ' . $error->getMessage(), 'error');
            wp_send_json_error(array('message' => $error instanceof \RuntimeException ? $error->getMessage() : 'Impossibile spostare la prenotazione. Ricarica i dettagli e riprova.'));
        }

        Slot_Repository::log(sprintf('Slot change: Order %d, Item %d, Old Slot %d → New Slot %d, Qty %d', $order_id, $item_id, $old_slot_id, $new_slot_id, $quantity));
        wp_send_json_success(array(
            'message' => sprintf('Prenotazione #%d spostata al %s (%d posti).', $order_id, Plugin::format_datetime_italian($new_slot['start_datetime']), $quantity),
            'destination_slot_id' => $new_slot_id,
        ));
    }

    /**
     * AJAX: Send course reminder email to a single participant.
     */
    public function ajax_send_slot_reminder()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $slot_id        = isset($_POST['slot_id']) ? absint($_POST['slot_id']) : 0;
        $customer_email = isset($_POST['customer_email']) ? sanitize_email($_POST['customer_email']) : '';
        $customer_name  = isset($_POST['customer_name']) ? sanitize_text_field(wp_unslash($_POST['customer_name'])) : '';
        $quantity       = isset($_POST['quantity']) ? absint($_POST['quantity']) : 1;
        $course_name    = isset($_POST['course_name']) ? sanitize_text_field(wp_unslash($_POST['course_name'])) : '';
        $course_date    = isset($_POST['course_date']) ? sanitize_text_field(wp_unslash($_POST['course_date'])) : '';
        $course_time    = isset($_POST['course_time']) ? sanitize_text_field(wp_unslash($_POST['course_time'])) : '';
        $course_end_time = isset($_POST['course_end_time']) ? sanitize_text_field(wp_unslash($_POST['course_end_time'])) : '';

        if (! $slot_id) {
            wp_send_json_error(array('message' => 'ID slot non valido.'));
        }

        if (! $customer_email || ! is_email($customer_email)) {
            wp_send_json_error(array('message' => 'Indirizzo email non valido.'));
        }

        // Send the reminder email.
        $result = $this->send_course_reminder_email(array(
            'recipient'         => $customer_email,
            'customer_name'     => $customer_name,
            'course_name'       => $course_name,
            'course_date'       => $course_date,
            'course_time'       => $course_time,
            'course_end_time'   => $course_end_time,
            'participant_count' => $quantity,
        ));

        if ($result) {
            Slot_Repository::log(sprintf(
                'Reminder email sent: Slot %d, Email %s',
                $slot_id,
                $customer_email
            ));

            wp_send_json_success(array(
                'message' => sprintf('Promemoria inviato a %s.', $customer_email)
            ));
        } else {
            wp_send_json_error(array(
                'message' => 'Impossibile inviare l\'email. Verifica che l\'email di promemoria sia abilitata in WooCommerce → Impostazioni → Email.'
            ));
        }
    }

    /**
     * AJAX: Send course reminder email to all participants of a slot.
     */
    public function ajax_send_slot_reminder_all()
    {
        check_ajax_referer('eva_admin_nonce', 'nonce');

        if (! current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => 'Permesso negato.'));
        }

        $slot_id = isset($_POST['slot_id']) ? absint($_POST['slot_id']) : 0;

        if (! $slot_id) {
            wp_send_json_error(array('message' => 'ID slot non valido.'));
        }

        $slot = $this->slot_repository->get_slot($slot_id);
        if (! $slot) {
            wp_send_json_error(array('message' => 'Slot non trovato.'));
        }

        // Get product name.
        $product = get_post($slot['product_id']);
        $course_name = $product ? $product->post_title : 'Corso';

        // Format date/time.
        $start_dt = \DateTime::createFromFormat('Y-m-d H:i:s', $slot['start_datetime']);
        $end_dt = $slot['end_datetime'] ? \DateTime::createFromFormat('Y-m-d H:i:s', $slot['end_datetime']) : null;

        $course_date = $start_dt ? $start_dt->format('d/m/Y') : '';
        $course_time = $start_dt ? $start_dt->format('H:i') : '';
        $course_end_time = $end_dt ? $end_dt->format('H:i') : '';

        // Get all bookings for this slot.
        $bookings = $this->get_orders_for_slot($slot_id);

        if (empty($bookings)) {
            wp_send_json_error(array('message' => 'Nessuna prenotazione per questo slot.'));
        }

        $sent_count = 0;
        $failed = array();
        $skipped = array();

        foreach ($bookings as $booking) {
            $email = $booking['customer_email'];

            // Validate email.
            if (empty($email) || ! is_email($email)) {
                $skipped[] = $booking['customer_name'] ?: 'Ordine #' . $booking['order_id'];
                continue;
            }

            $result = $this->send_course_reminder_email(array(
                'recipient'         => $email,
                'customer_name'     => $booking['customer_name'],
                'course_name'       => $course_name,
                'course_date'       => $course_date,
                'course_time'       => $course_time,
                'course_end_time'   => $course_end_time,
                'participant_count' => $booking['quantity'],
            ));

            if ($result) {
                $sent_count++;
            } else {
                $failed[] = $email;
            }
        }

        Slot_Repository::log(sprintf(
            'Bulk reminder emails sent: Slot %d, Sent %d, Failed %d, Skipped %d',
            $slot_id,
            $sent_count,
            count($failed),
            count($skipped)
        ));

        $message = sprintf('Promemoria inviati: %d su %d.', $sent_count, count($bookings));

        if (! empty($failed)) {
            $message .= sprintf(' Falliti: %d.', count($failed));
        }

        if (! empty($skipped)) {
            $message .= sprintf(' Saltati (email non valida): %d.', count($skipped));
        }

        if ($sent_count === 0 && ! empty($failed)) {
            wp_send_json_error(array(
                'message' => 'Nessun promemoria inviato. Verifica che l\'email di promemoria sia abilitata in WooCommerce → Impostazioni → Email.',
                'sent'    => $sent_count,
                'failed'  => count($failed),
                'skipped' => count($skipped),
            ));
        }

        wp_send_json_success(array(
            'message' => $message,
            'sent'    => $sent_count,
            'failed'  => count($failed),
            'skipped' => count($skipped),
        ));
    }

    /**
     * Send a course reminder email.
     *
     * @param array $args Email arguments.
     * @return bool Whether the email was sent.
     */
    private function send_course_reminder_email($args)
    {
        // Get the WooCommerce mailer.
        $mailer = WC()->mailer();
        $emails = $mailer->get_emails();

        // Find our reminder email class.
        if (! isset($emails['WC_Email_Course_Reminder'])) {
            return false;
        }

        $reminder_email = $emails['WC_Email_Course_Reminder'];

        // Trigger the email.
        return $reminder_email->trigger($args);
    }
}
