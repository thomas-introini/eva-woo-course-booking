<?php
/** Run with wp eval-file; all mail is intercepted and fixtures are removed. Optional args: legacy|hpos, preview directory. */
use Eva_Course_Bookings\Gift_Delivery;
use Eva_Course_Bookings\Plugin;
use Eva_Course_Bookings\Voucher_Pdf;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfType;

if (! defined('WP_CLI') || ! WP_CLI || ! class_exists(Plugin::class)) {
    throw new RuntimeException('Run with WP-CLI and WooCommerce active.');
}
$check = static function ($condition, $message) {
    if (! $condition) { throw new RuntimeException($message); }
};
$mode = $args[0] ?? '';
$preview_directory = $args[1] ?? '';
$storage_filter = static function ($value) use ($mode) { return in_array($mode, array('legacy', 'hpos'), true) ? ('hpos' === $mode ? 'yes' : 'no') : $value; };
add_filter('pre_option_woocommerce_custom_orders_table_enabled', $storage_filter);
$posts = array();
$orders = array();
$mails = array();
$fail_recipient = '';
$fail_alert = false;
$header_logo = static function () { return 'https://example.test/eva-email-logo.png'; };
$preview_logo = static function () { return 'https://example.test/eva-preview-logo.png'; };
$temporary_files = array();
$saved_post = $_POST;
$saved_get = $_GET;
$saved_request = $_REQUEST;
$saved_cart = WC()->cart;
$saved_session = WC()->session;
$saved_user = get_current_user_id();
$saved_timezone = get_option('timezone_string');
$saved_vouchers = get_option(Voucher_Pdf::OPTION);
$saved_email_settings = get_option('woocommerce_eva_course_gift_settings');
$saved_completed = get_option('woocommerce_eva_course_completed_order_settings');
if (! class_exists('WC_Admin_Meta_Boxes')) {
    require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
}
$saved_meta_box_errors = WC_Admin_Meta_Boxes::$meta_box_errors;
$capture = static function ($result, $mail) use (&$mails, &$fail_recipient, &$fail_alert, &$temporary_files) {
    $mail['pdf_bytes'] = array();
    foreach ((array) ($mail['attachments'] ?? array()) as $path) {
        if (! $path) { continue; }
        $temporary_files[] = $path;
        $mail['pdf_bytes'][] = file_get_contents($path);
    }
    $mails[] = $mail;
    return (! $fail_recipient || ! in_array($fail_recipient, (array) $mail['to'], true)) && (! $fail_alert || ! in_array('alerts@example.test', (array) $mail['to'], true));
};
add_filter('pre_wp_mail', $capture, PHP_INT_MAX, 2);
// Emulate W3 Total Cache's public API when it is not installed in the test store.
if (! function_exists('w3tc_flush_post')) {
    function w3tc_flush_post($post_id, $force = false) { do_action('w3tc_flush_post', $post_id, $force); }
}
$cache_purges = array();
$capture_cache_purge = static function ($post_id, $force) use (&$cache_purges) {
    $cache_purges[] = array($post_id, $force, (int) get_post_meta($post_id, '_eva_gift_pdf_id', true));
};
add_action('w3tc_flush_post', $capture_cache_purge, 10, 2);
$plugin = Plugin::get_instance();
$service = $plugin->gift_delivery;
$gift_badge_count = static function () use ($plugin) {
    $saved_filters = $_GET;
    $_GET = array('tab' => 'invii_regalo', 'gift_status' => 'sent');
    ob_start();
    $plugin->admin->render_main_page();
    $html = ob_get_clean();
    $_GET = $saved_filters;
    preg_match('/Invii regalo(?: <span class="eva-pending-badge">(\d+)<\/span>)?/', $html, $badge);
    return (int) ($badge[1] ?? 0);
};
$fresh = static function ($item) { $item->read_meta_data(true); return $item; };
$make_order = static function ($product, $data, $due, $gift = true) use (&$orders) {
    $order = new WC_Order();
    $order->set_billing_email('buyer@example.test');
    $order->set_billing_address_1('PRIVATE BILLING ADDRESS');
    $order->set_billing_first_name('Private buyer');
    $order->save();
    $orders[] = $order;
    $item = new WC_Order_Item_Product();
    $item->set_product($product);
    $item->set_quantity(2);
    $item->add_meta_data('_eva_pending_booking', 'yes');
    $item->add_meta_data('_eva_gift_email', 'recipient@example.test');
    if ($gift) {
        $item->add_meta_data('_eva_gift_data', $data);
        $item->add_meta_data('_eva_gift_due', $due);
        $item->add_meta_data('_eva_gift_status', 'awaiting_payment');
    }
    $order->add_item($item);
    $order->save();
    return array($order, $item);
};

try {
    update_option('timezone_string', 'Europe/Rome');
    $settings = Voucher_Pdf::defaults();
    $settings['error_email'] = 'alerts@example.test';
    update_option(Voucher_Pdf::OPTION, $settings);
    update_option('woocommerce_eva_course_gift_settings', array('enabled' => 'yes', 'email_type' => 'html'));
    Voucher_Pdf::load_library();
    $background = new tFPDF('L', 'mm', 'A4');
    $background->AddPage();
    $background->SetFont('Helvetica', '', 28);
    $background->SetXY(20, 25);
    $background->Cell(257, 20, 'EVA - CORSO IN REGALO', 0, 0, 'C');
    $background->SetFontSize(15);
    $background->SetXY(20, 50);
    $background->Cell(257, 10, 'Un viaggio nel mondo del caffe', 0, 0, 'C');
    $upload = wp_upload_bits('eva-voucher-test.pdf', null, $background->Output('S'));
    $check(! $upload['error'], 'Test PDF upload must succeed.');
    $attachment = wp_insert_attachment(array('post_title' => 'Voucher test', 'post_mime_type' => 'application/pdf'), $upload['file']);
    $posts[] = $attachment;
    $product = new WC_Product_Simple();
    $product->set_name('Corso caffè regalo');
    $product->set_regular_price('30');
    $product->update_meta_data('_eva_course_enabled', 'yes');
    $product->update_meta_data('_eva_course_skip_slot', 'yes');
    $product->update_meta_data('_eva_gift_pdf_id', $attachment);
    $product->save();
    $posts[] = $product->get_id();
    $admin = get_users(array('role' => 'administrator', 'number' => 1));
    wp_set_current_user($admin[0]->ID);
    update_post_meta($product->get_id(), '_eva_gift_pdf_id', 0);
    $unfinished_layout = $settings;
    $unfinished_layout['fields']['note']['x'] = 1000;
    update_option(Voucher_Pdf::OPTION, $unfinished_layout);
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => (string) $attachment);
    WC_Admin_Meta_Boxes::$meta_box_errors = array();
    $cache_purges = array();
    $plugin->gift_admin->save_product($product->get_id());
    $check((int) get_post_meta($product->get_id(), '_eva_gift_pdf_id', true) === $attachment, 'A PDF selection must persist before its layout is configured.');
    $check($cache_purges === array(array($product->get_id(), true, $attachment)), 'Saving a PDF must purge its product page after persisting the selection, even with an unfinished layout.');
    $check(strpos(implode(' ', WC_Admin_Meta_Boxes::$meta_box_errors), 'PDF associato') !== false, 'Unfinished layout must show an actionable warning after saving the PDF.');
    ob_start(); $plugin->gift_admin->render_settings(); $unfinished_html = ob_get_clean();
    $check(strpos($unfinished_html, '<option value="' . $product->get_id() . '"') !== false, 'An assigned PDF must make the course selectable while configuring its layout.');
    $unfinished_rejected = false;
    try { Voucher_Pdf::render($product->get_id(), Voucher_Pdf::sample()); } catch (Throwable $error) { $unfinished_rejected = true; }
    $check($unfinished_rejected, 'Persisting a PDF selection must not bypass rendering validation.');
    update_option(Voucher_Pdf::OPTION, $settings);
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => (string) $product->get_id());
    $plugin->gift_admin->save_product($product->get_id());
    $check((int) get_post_meta($product->get_id(), '_eva_gift_pdf_id', true) === $attachment, 'A non-PDF media selection must not overwrite the existing PDF.');
    wp_set_current_user(0);
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => '0');
    $plugin->gift_admin->save_product($product->get_id());
    $check((int) get_post_meta($product->get_id(), '_eva_gift_pdf_id', true) === $attachment, 'Unauthorized users must not change the PDF assignment.');
    $check(1 === count($cache_purges), 'Invalid media and unauthorized saves must not purge product pages.');
    wp_set_current_user($admin[0]->ID);
    $_POST['eva_voucher_nonce'] = wp_create_nonce('eva_voucher_settings');
    $plugin->gift_admin->save_product($product->get_id());
    $check(0 === (int) get_post_meta($product->get_id(), '_eva_gift_pdf_id', true), 'Removing a PDF must persist.');
    $check(end($cache_purges) === array($product->get_id(), true, 0), 'Removing a PDF must purge its product page after clearing the selection.');
    ob_start(); $plugin->frontend->render_booking_selector($product->get_id()); $legacy_selector = ob_get_clean();
    $check(strpos($legacy_selector, 'name="eva_gift_email"') !== false && strpos($legacy_selector, 'name="eva_gift_mode"') === false, 'Courses without a saved PDF must retain the legacy gift form.');
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => (string) $attachment);
    WC_Admin_Meta_Boxes::$meta_box_errors = array();
    $plugin->gift_admin->save_product($product->get_id());
    $check((int) get_post_meta($product->get_id(), '_eva_gift_pdf_id', true) === $attachment && ! WC_Admin_Meta_Boxes::$meta_box_errors, 'A configured PDF must save without errors.');
    // Two courses must remain independent, including when edited from the settings tab.
    $large_background = new tFPDF('L', 'mm', array(437.4, 616.7));
    $large_background->AddPage();
    $large_background->SetFont('Helvetica', '', 28);
    $large_background->Text(55, 30, 'LARGE COURSE VOUCHER');
    $large_upload = wp_upload_bits('eva-large-voucher-test.pdf', null, $large_background->Output('S'));
    $check(! $large_upload['error'], 'Large PDF upload must succeed.');
    $large_attachment = wp_insert_attachment(array('post_title' => 'Large voucher test', 'post_mime_type' => 'application/pdf'), $large_upload['file']);
    $posts[] = $large_attachment;
    $second_product = new WC_Product_Simple();
    $second_product->set_name('Second course with independent layout');
    $second_product->set_regular_price('40');
    $second_product->update_meta_data('_eva_course_enabled', 'yes');
    $second_product->update_meta_data('_eva_course_skip_slot', 'yes');
    $second_product->save();
    $posts[] = $second_product->get_id();
    $check(Voucher_Pdf::layout($second_product->get_id()) === $settings['fields'], 'Unconfigured products must start from the previous global coordinates.');
    ob_start(); $plugin->gift_admin->render_settings(); $course_choices = ob_get_clean();
    $check(strpos($course_choices, $second_product->get_name()) !== false, 'The settings selector must include courses without PDFs.');
    $large_fields = $settings['fields'];
    foreach ($large_fields as &$field) { $field['x'] += 30; $field['y'] += 100; }
    unset($field);
    $large_fields['note']['y'] = 350;
    $large_fields['note']['size'] = 40;
    $large_fields['recipient']['color'] = '#336699';
    $first_layout = Voucher_Pdf::layout($product->get_id());
    $redirect = '';
    $stop_redirect = static function ($location) use (&$redirect) {
        $redirect = $location;
        throw new RuntimeException('gift-test-redirect');
    };
    add_filter('wp_redirect', $stop_redirect, -1000);
    try {
        $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), 'voucher_product_id' => $second_product->get_id(), '_eva_gift_pdf_id' => $large_attachment, 'voucher' => array('fields' => $large_fields, 'width' => 1, 'height' => 1));
        $_REQUEST = $_POST;
        $cache_purges = array();
        try { $plugin->gift_admin->save_course(); } catch (RuntimeException $error) { $check('gift-test-redirect' === $error->getMessage(), $error->getMessage()); }
        $check(strpos($redirect, 'voucher_product_id=' . $second_product->get_id()) !== false, 'Settings save must retain the selected course.');
        $check($cache_purges === array(array($second_product->get_id(), true, $large_attachment)), 'Saving from the course settings must purge only the selected product page.');
        $check(Voucher_Pdf::layout($second_product->get_id()) == $large_fields && Voucher_Pdf::layout($product->get_id()) === $first_layout, 'Saving a course from settings must not change another course.');
        $_POST['voucher']['fields']['reference']['enabled'] = '0';
        try { $plugin->gift_admin->save_course(); } catch (RuntimeException $error) { $check('gift-test-redirect' === $error->getMessage(), $error->getMessage()); }
        $check('0' === Voucher_Pdf::layout($second_product->get_id())['reference']['enabled'] && Voucher_Pdf::layout($product->get_id()) === $first_layout, 'Settings saves must persist exclusions only for the selected course.');
        $_POST['voucher']['fields'] = $large_fields;
        try { $plugin->gift_admin->save_course(); } catch (RuntimeException $error) { $check('gift-test-redirect' === $error->getMessage(), $error->getMessage()); }
        $_POST = array('voucher' => array('error_email' => 'alerts@example.test'));
        $_REQUEST = array('_wpnonce' => wp_create_nonce('eva_voucher_settings'));
        try { $plugin->gift_admin->save_settings(); } catch (RuntimeException $error) { $check('gift-test-redirect' === $error->getMessage(), $error->getMessage()); }
        $check(Voucher_Pdf::settings()['fields'] === $settings['fields'] && Voucher_Pdf::layout($second_product->get_id()) == $large_fields, 'Global notification settings must preserve legacy and product coordinates.');
        $check(3 === count($cache_purges), 'Saving the notification email must not purge product pages.');
    } finally { remove_filter('wp_redirect', $stop_redirect, -1000); }
    $size = Voucher_Pdf::dimensions($large_attachment);
    $check(abs($size['width'] - 616.7) < 0.1 && abs($size['height'] - 437.4) < 0.1, 'Page dimensions must come from the PDF, ignoring submitted dimensions.');
    $large_bytes = Voucher_Pdf::render($second_product->get_id(), Voucher_Pdf::sample());
    $check(strpos($large_bytes, 'GreatVibes') !== false && strpos($large_bytes, 'Yrsa') !== false && strpos($large_bytes, 'DejaVuSansCondensed') !== false, 'Vouchers must embed Great Vibes for messages, Yrsa for names, and DejaVu for booking details.');
    // Preview exits after sending the PDF, so exercise it in a separate WordPress process.
    $preview_code = 'namespace Eva_Course_Bookings;
        function header($value) {
            if (stripos($value, "Content-Length:") === 0) {
                throw new \\RuntimeException("Preview must leave response framing to the server.");
            }
            \\header($value);
        }
        \\wp_set_current_user(' . (int) $admin[0]->ID . ');
        $_POST = array("voucher_product_id" => ' . (int) $second_product->get_id() . ', "eva_voucher_nonce" => \\wp_create_nonce("eva_voucher_settings"));
        $_REQUEST = $_POST;
        \\ob_start(static function ($buffer) { return "Output filter replaced the PDF."; });
        \\ob_start();
        echo "Buffered plugin notice.";
        Plugin::get_instance()->gift_admin->preview();';
    $preview_response = WP_CLI::runcommand('eval ' . escapeshellarg($preview_code), array('return' => 'all', 'exit_error' => false));
    $check(0 === $preview_response->return_code, 'PDF preview must succeed: ' . $preview_response->stderr);
    $check(strncmp($preview_response->stdout, '%PDF-', 5) === 0 && substr(rtrim($preview_response->stdout), -5) === '%%EOF', 'Preview must discard buffered notices and output filters and send the complete PDF.');
    $international = array_merge(Voucher_Pdf::sample(), array('recipient' => 'Мария', 'note' => 'Χρόνια πολλά'));
    $check(strncmp(Voucher_Pdf::render($product->get_id(), $international), '%PDF-', 5) === 0, 'Personal fields must retain Greek and Cyrillic support through the fallback font.');
    $pdf_content = static function ($bytes) {
        $parser = new \setasign\Fpdi\PdfParser\PdfParser(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
        return (new \setasign\Fpdi\PdfReader\PdfReader($parser))->getPage(1)->getContentStream();
    };
    $font_for_first_text = static function ($bytes) {
        $parser = new \setasign\Fpdi\PdfParser\PdfParser(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
        $page = (new \setasign\Fpdi\PdfReader\PdfReader($parser))->getPage(1);
        $resources = PdfType::resolve($page->getAttribute('Resources'), $parser);
        $fonts = PdfType::resolve(PdfDictionary::get($resources, 'Font'), $parser);
        preg_match_all('/\/(F\d+) [\d.]+ Tf/', strstr($page->getContentStream(), ' Tj', true), $used_fonts);
        $font = PdfType::resolve(PdfDictionary::get($fonts, end($used_fonts[1])), $parser);
        return PdfDictionary::get($font, 'BaseFont')->value;
    };
    $check(strpos($font_for_first_text($large_bytes), 'Yrsa') !== false, 'Recipient names must retain Yrsa.');
    $message_fields = $first_layout;
    foreach ($message_fields as &$field) { $field['enabled'] = false; }
    unset($field);
    $message_fields['note']['enabled'] = true;
    $accented_note = 'È un’esperienza speciale: caffè, felicità e più sorrisi!';
    $message_bytes = Voucher_Pdf::render($product->get_id(), array('note' => $accented_note), $message_fields);
    $check(strpos($font_for_first_text($message_bytes), 'GreatVibes') !== false && strpos($pdf_content($message_bytes), mb_convert_encoding($accented_note, 'UTF-16BE', 'UTF-8')) !== false, 'Messages must use Great Vibes and preserve Italian accents.');
    $fallback_bytes = Voucher_Pdf::render($product->get_id(), array('note' => 'Auguri → felicità'), $message_fields);
    $check(strpos($font_for_first_text($fallback_bytes), 'DejaVuSansCondensed') !== false && strpos($pdf_content($fallback_bytes), mb_convert_encoding('→', 'UTF-16BE', 'UTF-8')) !== false, 'Messages with characters absent from Great Vibes must retain the Unicode fallback.');
    $tokens = array('recipient' => 'RECIPIENTTOKEN', 'sender' => 'SENDERTOKEN', 'note' => 'NOTETOKEN', 'reference' => 'REFTOKEN', 'quantity' => '987');
    $legacy_fields = $first_layout;
    foreach ($legacy_fields as &$field) { unset($field['enabled'], $field['color']); }
    unset($field);
    $legacy_content = $pdf_content(Voucher_Pdf::render($product->get_id(), $tokens, $legacy_fields));
    $check(strpos($legacy_content, '0.000 g') !== false, 'Existing layouts without colors must keep black text.');
    $colored_fields = $first_layout;
    $colored_fields['recipient']['color'] = '#ff0000';
    $colored_content = $pdf_content(Voucher_Pdf::render($product->get_id(), $tokens, $colored_fields));
    foreach (array('recipient' => '1.000 0.000 0.000 rg', 'sender' => '0.000 g') as $name => $color) {
        $pattern = '/q ' . preg_quote($color, '/') . ' BT [^\r\n]*' . preg_quote(mb_convert_encoding($tokens[$name], 'UTF-16BE', 'UTF-8'), '/') . '/';
        $check(1 === preg_match($pattern, $colored_content), 'Each field must use its own color without inheriting the previous field color.');
    }
    foreach (array('red', '#12345', '#1234567', array('#112233')) as $color) {
        $invalid_color = $settings;
        $invalid_color['fields']['recipient']['color'] = $color;
        $check(is_wp_error(Voucher_Pdf::validate_settings($invalid_color)), 'Malformed text colors must be rejected.');
    }
    $font_size = static function ($bytes) use ($pdf_content) {
        preg_match_all('/\/F\d+ ([\d.]+) Tf/', strstr($pdf_content($bytes), ' Tj', true), $sizes);
        return (float) end($sizes[1]);
    };
    $minimum_layout = $settings;
    $minimum_layout['fields']['note']['size'] = 7;
    $check(! is_wp_error(Voucher_Pdf::validate_settings($minimum_layout)), 'A configured maximum of 7 pt must be accepted.');
    $minimum_layout['fields']['note']['size'] = 6.9;
    $check(is_wp_error(Voucher_Pdf::validate_settings($minimum_layout)), 'Font sizes below 7 pt must be rejected.');
    $long_fields = $first_layout;
    foreach ($long_fields as &$field) { $field['enabled'] = false; }
    unset($field);
    $long_fields['recipient'] = array_replace($long_fields['recipient'], array('enabled' => true, 'x' => 13, 'y' => 85, 'width' => 107, 'height' => 10, 'size' => 18));
    $long_name = Voucher_Pdf::render($product->get_id(), array('recipient' => str_repeat('W', 100)), $long_fields);
    $check($font_size($long_name) >= 7 && $font_size($long_name) < 9 && substr_count($pdf_content($long_name), "\0W") === 100, 'Long names must shrink below 9 pt without losing any characters.');
    $long_fields['recipient']['enabled'] = false;
    $long_fields['note'] = array_replace($long_fields['note'], array('enabled' => true, 'x' => 13, 'y' => 70, 'width' => 107, 'height' => 30, 'size' => 18));
    $long_note = Voucher_Pdf::render($product->get_id(), array('note' => str_repeat('W', 250)), $long_fields);
    $check($font_size($long_note) >= 7 && $font_size($long_note) < 9 && substr_count($pdf_content($long_note), "\0W") === 250, 'An existing 250-character unbroken message must fit without truncation.');
    $spaced_note = Voucher_Pdf::render($product->get_id(), array('note' => str_repeat('Tanti auguri! ', 19)), $long_fields);
    $check($font_size($spaced_note) >= 7 && $font_size($spaced_note) < 18 && substr_count($pdf_content($spaced_note), mb_convert_encoding('auguri!', 'UTF-16BE', 'UTF-8')) === 19, 'Long sentences must wrap at spaces and retain every word.');
    $paragraphs = "Primo paragrafo\nSecondo paragrafo\nTerzo paragrafo";
    $long_fields['note']['size'] = 14;
    $paragraph_content = $pdf_content(Voucher_Pdf::render($product->get_id(), array('note' => $paragraphs), $long_fields));
    $check(substr_count($paragraph_content, ' Tj') === 3, 'Manual line breaks must be retained.');
    foreach (explode("\n", $paragraphs) as $paragraph) {
        $check(strpos($paragraph_content, mb_convert_encoding($paragraph, 'UTF-16BE', 'UTF-8')) !== false, 'Each manual paragraph must remain complete.');
    }
    $short_note = Voucher_Pdf::render($product->get_id(), array('note' => 'Auguri!'), $long_fields);
    $check($font_size($short_note) === 14.0, 'Short text must retain the configured maximum font size.');
    $long_fields['note']['height'] = 3.3;
    $long_fields['note']['size'] = 48;
    $minimum_note = Voucher_Pdf::render($product->get_id(), array('note' => 'Auguri!'), $long_fields);
    $check($font_size($minimum_note) >= 7 && $font_size($minimum_note) <= 7.2, 'The readable minimum must be tested even when starting from 48 pt.');
    $check(Voucher_Pdf::layout($product->get_id()) === $first_layout, 'Automatic font fitting must not change the saved course layout.');
    foreach ($tokens as $name => $token) {
        $check(strpos($legacy_content, mb_convert_encoding($token, 'UTF-16BE', 'UTF-8')) !== false, 'Existing layouts without visibility flags must still render ' . $name . '.');
        $excluded = $first_layout;
        $excluded[$name]['enabled'] = '0';
        $excluded[$name]['x'] = 1000;
        $bytes = Voucher_Pdf::render($product->get_id(), $tokens, $excluded);
        $content = $pdf_content($bytes);
        foreach ($tokens as $other => $expected) {
            $present = strpos($content, mb_convert_encoding($expected, 'UTF-16BE', 'UTF-8')) !== false;
            $check($present === ($other !== $name), 'Excluding ' . $name . ' must omit only that component, even with unused coordinates outside the page.');
        }
        if ($preview_directory) {
            wp_mkdir_p($preview_directory);
            file_put_contents($preview_directory . '/without-' . $name . '.pdf', $bytes);
        }
    }
    $all_hidden = $first_layout;
    foreach ($all_hidden as &$field) { $field['enabled'] = false; }
    unset($field);
    $hidden_content = $pdf_content(Voucher_Pdf::render($product->get_id(), $tokens, $all_hidden));
    foreach ($tokens as $token) { $check(strpos($hidden_content, mb_convert_encoding($token, 'UTF-16BE', 'UTF-8')) === false, 'All components may be excluded, leaving the original artwork.'); }
    $hidden_note = $first_layout;
    $hidden_note['note']['enabled'] = false;
    $check(strncmp(Voucher_Pdf::render($product->get_id(), array_merge($tokens, array('note' => '🎂')), $hidden_note), '%PDF-', 5) === 0, 'Excluded fields must skip glyph and text-fit checks.');
    $invalid_flag = $settings;
    $invalid_flag['fields']['note']['enabled'] = array('bad');
    $check(is_wp_error(Voucher_Pdf::validate_settings($invalid_flag)), 'Malformed visibility flags must be rejected.');
    $preview_fields = $large_fields;
    $preview_fields['note']['x'] += 40;
    $preview_fields['recipient']['color'] = '#ff0000';
    $preview_bytes = Voucher_Pdf::render($second_product->get_id(), Voucher_Pdf::sample(), $preview_fields, $large_attachment);
    $check($preview_bytes !== $large_bytes && Voucher_Pdf::layout($second_product->get_id()) == $large_fields, 'Unsaved preview coordinates must affect output without persisting.');
    $check(strpos($pdf_content($preview_bytes), '1.000 0.000 0.000 rg') !== false, 'Preview must use unsaved text colors.');
    foreach (array('settings', 'product') as $screen) {
        $_GET = array('voucher_product_id' => $second_product->get_id());
        ob_start();
        'settings' === $screen ? $plugin->gift_admin->render_settings() : $plugin->gift_admin->product_field(get_post($second_product->get_id()));
        $editor_html = ob_get_clean();
        $check(1 === preg_match('/name="sample\[note\]"[^>]*maxlength="150"[^>]*data-max-breaks="2"/', $editor_html), 'Both editors must expose the new sample note limits.');
        $check(strpos($editor_html, '616.7') !== false && strpos($editor_html, 'voucher[fields][note][x]') !== false && strpos($editor_html, 'value="350"') !== false, 'Both editors must load the same course layout and PDF dimensions.');
        $check(5 === substr_count($editor_html, 'class="eva-voucher-field-enabled"') && strpos($editor_html, 'voucher[fields][reference][enabled]') !== false, 'Both screens must expose a visibility checkbox for every component.');
        $check(5 === substr_count($editor_html, 'class="eva-voucher-color"') && strpos($editor_html, 'value="#336699"') !== false, 'Both screens must expose a color picker for every component and load saved colors.');
        $check(5 === substr_count($editor_html, 'data-voucher-field=') && strpos($editor_html, 'eva-voucher-layout-export') !== false && strpos($editor_html, 'eva-voucher-layout-import') !== false, 'Both screens must expose layout export/import for every field.');
        $check(1 === preg_match('/type="file"[^>]*class="eva-voucher-layout-file"[^>]*accept="\.json,application\/json"[^>]*hidden/', $editor_html), 'Layout file selection must remain local and outside the submitted voucher fields.');
        $check(strpos($editor_html, 'name="voucher[width]"') === false, 'Page size must not be manually editable.');
        if ('product' === $screen) { $check(strpos($editor_html, '<form') === false, 'The product editor must not introduce a nested form.'); }
    }
    $excluded_fields = $large_fields;
    $excluded_fields['reference']['enabled'] = '0';
    $excluded_fields['quantity']['enabled'] = false;
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => $large_attachment, 'voucher' => array('fields' => $excluded_fields));
    $plugin->gift_admin->save_product($second_product->get_id());
    $check(Voucher_Pdf::layout($second_product->get_id()) == $excluded_fields && Voucher_Pdf::layout($product->get_id()) === $first_layout, 'Product saves must preserve component visibility and affect only that course.');
    ob_start(); $plugin->gift_admin->product_field(get_post($second_product->get_id())); $excluded_html = ob_get_clean();
    $check(3 === substr_count($excluded_html, 'checked=') && 10 === substr_count($excluded_html, 'readonly='), 'Excluded components must reopen unchecked with their coordinates retained as read-only.');
    $shared_fields = $first_layout;
    $shared_fields['note']['x'] += 10;
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => $attachment, 'voucher' => array('fields' => $shared_fields));
    $plugin->gift_admin->save_product($second_product->get_id());
    $check(Voucher_Pdf::layout($second_product->get_id()) == $shared_fields && Voucher_Pdf::layout($product->get_id()) === $first_layout, 'Courses sharing an attachment must still have independent coordinates.');
    $_POST['_eva_gift_pdf_id'] = $large_attachment;
    $_POST['voucher']['fields'] = $large_fields;
    $plugin->gift_admin->save_product($second_product->get_id());
    foreach (array(array('note' => array('x' => 1000)), array('sender' => 'malformed')) as $invalid_fields) {
        $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => $large_attachment, 'voucher' => array('fields' => array_replace($large_fields, $invalid_fields)));
        $plugin->gift_admin->save_product($second_product->get_id());
        $check(Voucher_Pdf::layout($second_product->get_id()) == $large_fields, 'An invalid layout must preserve the previous valid layout.');
    }
    $_POST = array('eva_voucher_nonce' => 'invalid', '_eva_gift_pdf_id' => 0);
    $plugin->gift_admin->save_product($second_product->get_id());
    $check((int) get_post_meta($second_product->get_id(), '_eva_gift_pdf_id', true) === $large_attachment, 'Invalid product nonce must not change its PDF.');
    $_POST = array('eva_voucher_nonce' => wp_create_nonce('eva_voucher_settings'), '_eva_gift_pdf_id' => $attachment, 'voucher' => array('fields' => $large_fields));
    $plugin->gift_admin->save_product($second_product->get_id());
    $check((int) get_post_meta($second_product->get_id(), '_eva_gift_pdf_id', true) === $attachment && Voucher_Pdf::layout($second_product->get_id()) == $large_fields, 'Replacing a PDF must retain the selection and previous coordinates even when they no longer fit.');
    $_POST['_eva_gift_pdf_id'] = $large_attachment;
    $plugin->gift_admin->save_product($second_product->get_id());
    $check(strncmp(Voucher_Pdf::render($product->get_id(), Voucher_Pdf::sample()), '%PDF-', 5) === 0, 'The original A4 course must still render independently.');
    if ($preview_directory) {
        wp_mkdir_p($preview_directory);
        file_put_contents($preview_directory . '/large-voucher.pdf', $large_bytes);
        file_put_contents($preview_directory . '/large-voucher-preview.pdf', $preview_bytes);
    }
    wp_set_current_user($saved_user);
    $_POST = $saved_post;
    WC_Admin_Meta_Boxes::$meta_box_errors = $saved_meta_box_errors;
    $date = (new DateTimeImmutable('tomorrow', wp_timezone()))->format('Y-m-d');
    $input = array('eva_skip_slot' => '1', 'eva_gift_recipient' => '1', 'eva_gift_email' => 'recipient@example.test', 'eva_gift_recipient_name' => 'Giulia Èva', 'eva_gift_sender' => 'Marco & amici', 'eva_gift_note' => "Buon compleanno!\nUn’esperienza speciale.", 'eva_gift_mode' => 'scheduled', 'eva_gift_date' => $date);
    $data = Gift_Delivery::purchase_data($product->get_id(), $input);
    $check(! is_wp_error($data), 'Valid Unicode gift details must render: ' . (is_wp_error($data) ? $data->get_error_message() : ''));
    $at_limit = Gift_Delivery::purchase_data($product->get_id(), array_merge($input, array('eva_gift_note' => str_repeat('è', 150))));
    $check(! is_wp_error($at_limit) && 150 === mb_strlen($at_limit['note']), 'Exactly 150 Unicode characters must be allowed.');
    $clean_note = Gift_Delivery::purchase_data($product->get_id(), array_merge($input, array('eva_gift_note' => " \r\n Auguri! \r\n \t\r\n Ti vogliamo bene. \r\n ")));
    $check(! is_wp_error($clean_note) && "Auguri!\nTi vogliamo bene." === $clean_note['note'], 'Gift notes must remove blank lines, trim lines and normalize CRLF.');
    $check('' === Gift_Delivery::validate_note(" \n\t\r\n ") && "Uno\nDue\nTre" === Gift_Delivery::validate_note("Uno\rDue\rTre"), 'Notes must remain optional and allow exactly two manual breaks.');
    $check(! is_wp_error(Gift_Delivery::purchase_data($second_product->get_id(), $input)), 'Gift validation must use the second course’s own PDF and layout.');
    foreach (array('UTC', '+06:00', '+12:00', '-06:00') as $zone) {
        $today = (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('Y-m-d');
        $same_day = array_merge($data, array('date' => $today, 'timezone' => $zone));
        $allowed = Gift_Delivery::due_at($today, $zone) > time();
        $check($allowed === ! is_wp_error(Gift_Delivery::validate_data($product->get_id(), $same_day)), 'Same-day delivery must be allowed exactly while its 08:00 is still in the future (' . $zone . ').');
    }
    foreach (array(
        array('2026-10-26 00:19:00', '+02:00', '2026-10-26'),
        array('2026-10-26 07:59:59.999999', '+02:00', '2026-10-26'),
        array('2026-10-26 08:00:00', '+02:00', '2026-10-27'),
        array('2026-10-26 08:00:00.000001', '+02:00', '2026-10-27'),
        array('2026-10-26 23:59:59', '+02:00', '2026-10-27'),
        array('2026-12-31 08:00:00', 'Europe/Rome', '2027-01-01'),
        array('2027-03-28 07:59:59', 'Europe/Rome', '2027-03-28'),
        array('2027-10-31 08:00:00', 'Europe/Rome', '2027-11-01'),
    ) as $case) {
        $check($case[2] === Gift_Delivery::min_delivery_date(new DateTimeImmutable($case[0], new DateTimeZone($case[1]))), 'Picker minimum must follow the local 08:00 cutoff, including DST and year rollover: ' . $case[0]);
    }
    $check(Gift_Delivery::due_at('2027-03-28', 'Europe/Rome') === strtotime('2027-03-28 06:00:00 UTC'), 'Summer delivery must remain 08:00 local.');
    $check(Gift_Delivery::due_at('2027-10-31', 'Europe/Rome') === strtotime('2027-10-31 07:00:00 UTC'), 'Winter delivery must remain 08:00 local.');
    foreach (array(array('eva_gift_date' => '2027-02-30'), array('eva_gift_date' => current_datetime()->modify('yesterday')->format('Y-m-d')), array('eva_gift_sender' => ''), array('eva_gift_note' => str_repeat('x', 151)), array('eva_gift_note' => "Uno\nDue\nTre\nQuattro"), array('eva_gift_note' => 'Buon compleanno 🎂'), array('eva_gift_note' => array('bad')), array('eva_gift_sender' => array('bad'))) as $invalid) {
        $check(is_wp_error(Gift_Delivery::purchase_data($product->get_id(), array_merge($input, $invalid))), 'Invalid gift input must fail.');
    }
    $bad = $settings;
    $bad['fields']['note']['x'] = 1000;
    $check(is_wp_error(Voucher_Pdf::validate_settings($bad)), 'Out-of-page coordinates must fail.');
    $bad = $settings;
    $bad['error_email'] = 'invalid';
    $check(is_wp_error(Voucher_Pdf::validate_settings($bad)), 'Invalid alert email must fail.');
    $bad = $settings;
    $bad['fields']['note']['height'] = 1;
    $overflow = false;
    try { Voucher_Pdf::render($product->get_id(), $data, $bad['fields']); } catch (Throwable $error) { $overflow = true; }
    $check($overflow, 'Text overflow must fail rather than truncate.');

    WC()->session = new WC_Session_Handler();
    WC()->cart = new WC_Cart();
    $_POST = $input;
    $check($plugin->woo_integration->validate_add_to_cart(true, $product->get_id(), 2), 'Gift must pass product validation.');
    $cart = $plugin->woo_integration->add_cart_item_data(array(), $product->get_id(), 0);
    $cart = array_merge($cart, array('quantity' => 2, 'product_id' => $product->get_id(), 'data' => $product));
    $check($cart['eva_gift_delivery'] === $data, 'Gift payload must survive the cart.');
    WC()->cart->cart_contents = array('gift-test' => $cart);
    wc_clear_notices();
    $plugin->woo_integration->validate_checkout();
    $check(! wc_notice_count('error'), 'Valid gift must pass Classic checkout.');
    $plugin->woo_integration->validate_block_checkout(new WC_Order(), new WP_REST_Request());
    $cart_item = new WC_Order_Item_Product();
    $plugin->woo_integration->add_order_item_meta($cart_item, 'gift-test', $cart, new WC_Order());
    $check($cart_item->get_meta('_eva_gift_data') === $data && 'awaiting_payment' === $cart_item->get_meta('_eva_gift_status'), 'Gift state must persist at checkout.');
    foreach (array(str_repeat('x', 151), "Uno\nDue\nTre\nQuattro") as $invalid_note) {
        $cart['eva_gift_delivery']['note'] = $invalid_note;
        WC()->cart->cart_contents = array('gift-test' => $cart);
        wc_clear_notices();
        $plugin->woo_integration->validate_checkout();
        $check(wc_notice_count('error') > 0, 'Overlong or over-paragraphed gifts must fail Classic checkout.');
        $blocked = false;
        try { $plugin->woo_integration->validate_block_checkout(new WC_Order(), new WP_REST_Request()); } catch (Throwable $error) { $blocked = true; }
        $check($blocked, 'Overlong or over-paragraphed gifts must fail Block checkout.');
    }
    wc_clear_notices();

    ob_start();
    $plugin->frontend->render_booking_selector($product->get_id());
    $selector = ob_get_clean();
    $check(strpos($selector, 'name="eva_gift_recipient_name"') !== false && strpos($selector, 'name="eva_gift_note"') !== false && strpos($selector, 'name="eva_gift_date"') !== false, 'Product selector must contain gift controls.');
    $check(1 === preg_match('/id="eva-gift-note"[^>]*maxlength="150"[^>]*data-max-breaks="2"/', $selector), 'The storefront must expose the same note limits as server validation.');
    $check(strpos($selector, 'name="eva_gift_mode"') !== false && strpos($selector, 'value="now"') !== false && strpos($selector, 'value="scheduled"') !== false, 'A saved PDF must expose immediate/scheduled delivery choices alongside the date picker.');
    $check(1 === preg_match('/id="eva-gift-date"[^>]* min="([^"]+)"/', $selector, $date_min) && $date_min[1] === Gift_Delivery::min_delivery_date(current_datetime()), 'Rendered date picker must use the same delivery cutoff as validation.');

    $pending_gifts = $gift_badge_count();
    list($order, $item) = $make_order($product, $data, Gift_Delivery::due_at($date, $data['timezone']));
    $service->sync_order($order->get_id());
    $check(! as_has_scheduled_action(Gift_Delivery::HOOK, array($order->get_id(), $item->get_id()), Gift_Delivery::GROUP), 'Unpaid gifts must not queue.');
    $check($pending_gifts === $gift_badge_count(), 'The gift badge must exclude unpaid gifts.');
    $order->payment_complete();
    $fresh($item);
    $check('scheduled' === $item->get_meta('_eva_gift_status'), 'Paid Processing gifts must become scheduled.');
    $item->add_meta_data('_eva_experience_selection_mode', 'roastery');
    $item->add_meta_data('_eva_experience_purchase_mode', 'gift');
    $item->add_meta_data('Caffè', 'Scelgo in torrefazione');
    $item->add_meta_data('Esperienza', 'È un regalo');
    $item->save_meta_data();
    $item_id = $item->get_id();
    ob_start();
    include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-item-meta.php';
    do_action('woocommerce_after_order_itemmeta', $item_id, $item, $product);
    $order_item_html = ob_get_clean();
    $check(str_contains($order_item_html, 'Invio richiesto:') && str_contains($order_item_html, (new DateTimeImmutable($date))->format('d/m/Y') . ' 08:00'), 'WooCommerce order details must show a readable gift delivery time.');
    $check(str_contains($order_item_html, 'Stato invio:') && str_contains($order_item_html, 'Programmato'), 'WooCommerce order details must show a readable gift status.');
    $check(str_contains($order_item_html, 'Scelgo in torrefazione') && str_contains($order_item_html, 'È un regalo') && ! str_contains($order_item_html, '_eva_experience_'), 'WooCommerce order details must show only the readable experience fields.');
    $check(str_contains($order_item_html, 'Messaggio regalo:</strong> ' . nl2br(esc_html($data['note']))), 'WooCommerce order details must show the saved gift note with its line breaks.');
    $check($pending_gifts + 1 === $gift_badge_count(), 'The gift tab badge must count scheduled sends independently of delivery filters.');
    $action_id = as_next_scheduled_action(Gift_Delivery::HOOK, array($order->get_id(), $item->get_id()), Gift_Delivery::GROUP);
    $check((int) $action_id === (int) $item->get_meta('_eva_gift_due'), 'Requested delivery time must be scheduled exactly.');
    $service->sync_order($order->get_id());
    $jobs = as_get_scheduled_actions(array('hook' => Gift_Delivery::HOOK, 'args' => array($order->get_id(), $item->get_id()), 'status' => 'pending', 'per_page' => -1), 'ids');
    $check(1 === count($jobs), 'Repeated payment hooks must not create duplicate jobs.');
    $check(is_wp_error($service->send($order->get_id(), $item->get_id())), 'Cron must not send before the requested date.');
    $email = WC()->mailer()->get_emails()['WC_Email_Course_Gift'];
    $email->enabled = 'yes';
    add_filter('pre_option_woocommerce_email_header_image', $header_logo);
    if (class_exists(\Automattic\WooCommerce\Internal\Admin\EmailPreview\EmailPreview::class)) {
        add_filter('pre_transient_woocommerce_email_header_image', $preview_logo);
        $preview = wc_get_container()->get(\Automattic\WooCommerce\Internal\Admin\EmailPreview\EmailPreview::class);
        $preview->set_email_type(get_class($email));
        $preview_html = $preview->render();
        $check(strpos($preview_html, 'Giulia Rossi') !== false && strpos($preview_html, 'Corso di caffè') !== false, 'WooCommerce gift previews must render sample gift details.');
        $check(strpos($preview_html, $preview_logo()) !== false, 'Gift previews must use the live WooCommerce logo setting.');
        $check(strpos($preview->get_subject(), 'Corso di caffè') !== false, 'Gift preview subjects must populate the course placeholder.');
        $check(strpos($email->get_content_plain(), 'Giulia Rossi') !== false && array() === $email->get_attachments(), 'Plain previews must contain sample details without a voucher attachment.');
        $other_email = WC()->mailer()->get_emails()['WC_Email_Customer_Completed_Order'];
        $check($email->prepare_preview($other_email) === $other_email, 'Gift preview setup must leave other emails unchanged.');
        remove_filter('pre_transient_woocommerce_email_header_image', $preview_logo);
    }
    $mails = array();
    $check(true === $service->send($order->get_id(), $item->get_id(), true), 'Admin must be able to send future gifts.');
    $fresh($item);
    $check('sent' === $item->get_meta('_eva_gift_status') && $item->get_meta('_eva_gift_sent_at') > 0, 'Successful send must record timestamp.');
    $check($pending_gifts === $gift_badge_count(), 'Successfully sent gifts must leave the pending badge.');
    $check(1 === count($mails) && in_array('recipient@example.test', (array) $mails[0]['to'], true), 'Gift email must go only to its recipient.');
    $check(strpos($mails[0]['message'], 'PRIVATE BILLING ADDRESS') === false && strpos($mails[0]['message'], 'Mittente del regalo: Marco &amp; amici') !== false, 'Gift email must show the sender and protect billing details.');
    $check(strpos($mails[0]['message'], 'per 2 partecipanti.') !== false, 'Gift emails must use plural wording for multiple participants.');
    $check(strpos($mails[0]['message'], $header_logo()) !== false && strpos($mails[0]['message'], 'Giulia Rossi') === false, 'Actual gift emails must include the saved WooCommerce logo and real gift details.');
    remove_filter('pre_option_woocommerce_email_header_image', $header_logo);
    $check(1 === count($mails[0]['pdf_bytes']) && strncmp($mails[0]['pdf_bytes'][0], '%PDF-', 5) === 0, 'Email must attach a real PDF.');
    $pdf_key = Gift_Delivery::SENT_PDF_OPTION_PREFIX . $item->get_id();
    $check(base64_decode(get_option($pdf_key), true) === $mails[0]['pdf_bytes'][0] && 'yes' === $item->get_meta(Gift_Delivery::SENT_PDF_META), 'The retained PDF must match the email attachment byte for byte.');
    $check(! array_key_exists($pdf_key, wp_load_alloptions()), 'Sent PDF copies must not be loaded on unrelated requests.');
    $check(! as_has_scheduled_action(Gift_Delivery::HOOK, array($order->get_id(), $item->get_id()), Gift_Delivery::GROUP), 'Manual success must cancel the scheduled job.');
    $check(is_wp_error($service->send($order->get_id(), $item->get_id(), true)) && 1 === count($mails), 'Sent gifts must never be sent twice.');
    foreach ($temporary_files as $file) { $check(! file_exists($file), 'Temporary attachments must be deleted.'); }
    if ($preview_directory) {
        wp_mkdir_p($preview_directory);
        file_put_contents($preview_directory . '/personalized-voucher.pdf', $mails[0]['pdf_bytes'][0]);
        file_put_contents($preview_directory . '/course-template.pdf', $background->Output('S'));
        file_put_contents($preview_directory . '/gift-email.html', $mails[0]['message']);
    }

    update_post_meta($second_product->get_id(), Voucher_Pdf::LAYOUT_META, $excluded_fields);
    list($large_order, $large_item) = $make_order($second_product, $data, time() + DAY_IN_SECONDS);
    $large_order->payment_complete();
    $mails = array();
    $check(true === $service->send($large_order->get_id(), $large_item->get_id(), true), 'Manual delivery must use the second course layout.');
    $probe = new \setasign\Fpdi\Tfpdf\Fpdi();
    $check(1 === $probe->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($mails[0]['pdf_bytes'][0])), 'The second course email must have a single-page attachment.');
    $sent_size = $probe->getTemplateSize($probe->importPage(1));
    $check(abs($sent_size['width'] - 616.7) < 0.1 && abs($sent_size['height'] - 437.4) < 0.1, 'Actual delivery must preserve the selected course PDF size.');

    $sent_content = $pdf_content($mails[0]['pdf_bytes'][0]);
    $check(strpos($sent_content, '0.200 0.400 0.600 rg') !== false, 'Actual email attachments must use the saved course text colors.');
    $check(strpos($sent_content, mb_convert_encoding('Riferimento prenotazione:', 'UTF-16BE', 'UTF-8')) === false && strpos($sent_content, mb_convert_encoding('Partecipanti:', 'UTF-16BE', 'UTF-8')) === false, 'Actual email attachments must respect the product’s excluded components.');
    update_post_meta($second_product->get_id(), Voucher_Pdf::LAYOUT_META, $large_fields);
    $large_pdf_key = Gift_Delivery::SENT_PDF_OPTION_PREFIX . $large_item->get_id();
    $check(base64_decode(get_option($large_pdf_key), true) === $mails[0]['pdf_bytes'][0], 'Later layout changes must leave the saved copy intact.');

    $purchased_data = array_merge($data, array('note' => str_repeat('Auguri! ', 40) . "\nUno\nDue\nTre"));
    list($purchased_order, $purchased_item) = $make_order($product, $purchased_data, time() + DAY_IN_SECONDS);
    $purchased_order->payment_complete();
    $check(true === $service->send($purchased_order->get_id(), $purchased_item->get_id(), true), 'Purchased gift messages must not be rejected by the new note limits.');

    list($failed_order, $failed_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $failed_order->payment_complete();
    $fail_recipient = 'recipient@example.test';
    $mails = array();
    $check(is_wp_error($service->send($failed_order->get_id(), $failed_item->get_id(), true)), 'Transport rejection must fail.');
    $fresh($failed_item);
    $check('failed' === $failed_item->get_meta('_eva_gift_status') && ! $failed_item->get_meta('_eva_gift_sent_at'), 'Failed sends must not have a sent timestamp.');
    $failed_pdf_key = Gift_Delivery::SENT_PDF_OPTION_PREFIX . $failed_item->get_id();
    $check(false === get_option($failed_pdf_key) && ! $failed_item->get_meta(Gift_Delivery::SENT_PDF_META), 'Rejected sends must not leave a sent PDF.');
    $check($pending_gifts === $gift_badge_count(), 'Failed gifts awaiting manual retry must not count as scheduled sends.');
    $alerts = array_filter($mails, static function ($mail) { return in_array('alerts@example.test', (array) $mail['to'], true); });
    $check(1 === count($alerts), 'Each failed attempt must notify the configured address once.');
    $check(! as_has_scheduled_action(Gift_Delivery::HOOK, array($failed_order->get_id(), $failed_item->get_id()), Gift_Delivery::GROUP), 'Failures must not retry automatically.');
    $fail_recipient = '';
    $check(true === $service->send($failed_order->get_id(), $failed_item->get_id(), true), 'Manual retry must succeed after fixing transport.');
    $fresh($failed_item);
    $check(2 === count($failed_item->get_meta('_eva_gift_history')), 'Failure and retry history must remain available.');
    $check('yes' === $failed_item->get_meta(Gift_Delivery::SENT_PDF_META) && false !== get_option($failed_pdf_key), 'Successful retries must save the attachment.');

    list($unsaved_order, $unsaved_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $unsaved_order->payment_complete();
    $block_archive = 'pre_update_option_' . Gift_Delivery::SENT_PDF_OPTION_PREFIX . $unsaved_item->get_id();
    add_filter($block_archive, '__return_false');
    $mails = array();
    $result = $service->send($unsaved_order->get_id(), $unsaved_item->get_id(), true);
    remove_filter($block_archive, '__return_false');
    $check(is_wp_error($result) && 1 === count($mails) && in_array('alerts@example.test', (array) $mails[0]['to'], true), 'An archive failure must be reported before the recipient is emailed.');

    list($alert_order, $alert_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $alert_order->payment_complete();
    $fail_recipient = 'recipient@example.test';
    $fail_alert = true;
    $mails = array();
    $check(is_wp_error($service->send($alert_order->get_id(), $alert_item->get_id(), true)) && 2 === count($mails), 'A failed error notification must not recurse.');
    $fail_recipient = '';
    $fail_alert = false;
    $alert_order->update_status('pending');
    $alert_order->update_status('processing');
    $check('failed' === $fresh($alert_item)->get_meta('_eva_gift_status'), 'Status toggles must not automatically retry failed mail.');
    $alert_order->update_status('cancelled');
    $check('cancelled' === $fresh($alert_item)->get_meta('_eva_gift_status'), 'Cancellation must also cancel previously failed gifts.');

    list($disabled_order, $disabled_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $disabled_order->payment_complete();
    $email->enabled = 'no';
    $mails = array();
    $check(is_wp_error($service->send($disabled_order->get_id(), $disabled_item->get_id(), true)), 'Disabled gift email must be a visible delivery failure.');
    $check(1 === count($mails) && in_array('alerts@example.test', (array) $mails[0]['to'], true), 'Disabled gift email must still notify the administrator.');
    $email->enabled = 'yes';

    list($refund_order, $refund_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $refund_order->payment_complete();
    $refund = wc_create_refund(array('order_id' => $refund_order->get_id(), 'amount' => 0, 'line_items' => array($refund_item->get_id() => array('qty' => 1, 'refund_total' => 0, 'refund_tax' => array()))));
    $check(! is_wp_error($refund), 'Partial quantity refund fixture must succeed.');
    $orders[] = $refund;
    $refund_order = wc_get_order($refund_order->get_id());
    $check(1 === Gift_Delivery::remaining($refund_order, $refund_order->get_item($refund_item->get_id())), 'Partial refunds must reduce voucher participants.');
    $mails = array();
    $check(true === $service->send($refund_order->get_id(), $refund_item->get_id(), true) && strpos($mails[0]['message'], 'per 1 partecipante.') !== false, 'Partially refunded voucher must cover only remaining participants and use singular wording.');
    $check(strpos($email->get_content_plain(), 'per 1 partecipante.') !== false, 'Plain gift emails must use singular wording for one participant.');
    list($full_order, $full_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $full_order->payment_complete();
    $refund = wc_create_refund(array('order_id' => $full_order->get_id(), 'amount' => 0, 'line_items' => array($full_item->get_id() => array('qty' => 2, 'refund_total' => 0, 'refund_tax' => array()))));
    $check(! is_wp_error($refund), 'Full quantity refund fixture must succeed.');
    $orders[] = $refund;
    $service->sync_order($full_order->get_id());
    $check('cancelled' === $fresh($full_item)->get_meta('_eva_gift_status'), 'Fully refunded course lines must cancel delivery.');

    $page_id = wp_insert_post(array('post_type' => 'page', 'post_title' => 'Gift booking test', 'post_status' => 'publish', 'post_content' => '[eva_course_bookings_manage]'));
    $posts[] = $page_id;
    $completed_email = WC()->mailer()->get_emails()['WC_Email_Course_Completed_Order'];
    $completed_email->settings['booking_page_id'] = $page_id;
    $email->object = $order;
    $email->gift_item = $item;
    $email->gift_data = $data;
    $email->recipient = 'recipient@example.test';
    $plain = $email->get_content_plain();
    $check(strpos($plain, get_permalink($page_id)) !== false && strpos($plain, $data['note']) !== false && strpos($plain, 'PRIVATE BILLING ADDRESS') === false, 'Plain email must contain the booking link and note without billing information.');
    $check(strpos($plain, 'per 2 partecipanti.') !== false && strpos($plain, 'Mittente del regalo: Marco & amici') !== false, 'Plain gift emails must use plural wording and show the sender.');

    $invalid_pdf = false;
    try { Voucher_Pdf::render($product->get_id(), $data, null, $product->get_id()); } catch (Throwable $error) { $invalid_pdf = true; }
    $check($invalid_pdf, 'Non-PDF attachments must fail.');
    list($missing_order, $missing_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $missing_order->payment_complete();
    update_post_meta($product->get_id(), '_eva_gift_pdf_id', 0);
    $mails = array();
    $check(is_wp_error($service->send($missing_order->get_id(), $missing_item->get_id(), true)) && 1 === count($mails), 'Missing templates must fail and notify without mailing the recipient.');
    update_post_meta($product->get_id(), '_eva_gift_pdf_id', $attachment);
    foreach ($temporary_files as $file) { $check(! file_exists($file), 'All success/failure attachments must be cleaned up.'); }

    list($late_order, $late_item) = $make_order($product, $data, time() - DAY_IN_SECONDS);
    $late_order->payment_complete();
    $check(as_next_scheduled_action(Gift_Delivery::HOOK, array($late_order->get_id(), $late_item->get_id()), Gift_Delivery::GROUP) <= time(), 'Late payment must queue an immediate delivery.');
    $service->unschedule($late_order->get_id(), $late_item->get_id());
    $check(true === $service->send($late_order->get_id(), $late_item->get_id()), 'Overdue cron delivery must send.');

    list($legacy_order, $legacy_item) = $make_order($product, $data, time(), false);
    $legacy_order->payment_complete();
    $check(! as_has_scheduled_action(Gift_Delivery::HOOK, array($legacy_order->get_id(), $legacy_item->get_id()), Gift_Delivery::GROUP), 'Older gifts must never queue.');

    list($cancel_order, $cancel_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $cancel_order->payment_complete();
    $cancel_order->update_status('cancelled');
    $check('cancelled' === $fresh($cancel_item)->get_meta('_eva_gift_status'), 'Cancellation must cancel unsent gifts.');
    $check($pending_gifts === $gift_badge_count(), 'Cancelled gifts must leave the pending badge.');
    $check(is_wp_error($service->send($cancel_order->get_id(), $cancel_item->get_id(), true)), 'Cancelled gifts cannot be sent manually.');

    list($stale_order, $stale_item) = $make_order($product, $data, time() + DAY_IN_SECONDS);
    $stale_order->payment_complete();
    $stale_item->read_meta_data(true);
    $stale_item->update_meta_data('_eva_gift_status', 'sending');
    $stale_item->update_meta_data('_eva_gift_last_attempt', time() - HOUR_IN_SECONDS);
    $stale_item->save_meta_data();
    $check(is_wp_error($service->send($stale_order->get_id(), $stale_item->get_id(), true)), 'An in-flight claim must block a competing manual send.');
    $service->reconcile();
    $check('review' === $fresh($stale_item)->get_meta('_eva_gift_status'), 'Interrupted sends must require review.');

    $admin = get_users(array('role' => 'administrator', 'number' => 1));
    wp_set_current_user($admin[0]->ID);
    $_GET = array('gift_status' => 'sent');
    ob_start(); $plugin->gift_admin->render_deliveries(); $html = ob_get_clean();
    $check(strpos($html, 'Invii regalo') !== false && strpos($html, 'recipient@example.test') !== false && strpos($html, 'eva_voucher_send') === false, 'Sent history must render without a send button.');
    $check(strpos($html, 'eva_voucher_sent_pdf') !== false && strpos($html, 'eva_voucher_preview') !== false, 'Delivery history must offer the archived PDF and the current preview.');
    $_GET['voucher_product_id'] = $product->get_id();
    ob_start(); $plugin->gift_admin->render_settings(); $html = ob_get_clean();
    $check(strpos($html, 'voucher[fields][note][x]') !== false && strpos($html, 'eva-voucher-preview') !== false && strpos($html, 'alerts@example.test') !== false, 'Layout, preview, and notification settings must render.');
    wp_set_current_user(0);
    ob_start(); $plugin->gift_admin->render_deliveries(); $html = ob_get_clean();
    $check('' === $html, 'Unauthorized users must not see gift history.');
    $stop_die = static function () {
        return static function () { throw new RuntimeException('gift-test-access-denied'); };
    };
    add_filter('wp_die_handler', $stop_die, PHP_INT_MAX);
    try {
        foreach (array('preview', 'sent_pdf', 'save_settings', 'save_course', 'dimensions', 'send') as $method) {
            $denied = false;
            try { $plugin->gift_admin->$method(); } catch (RuntimeException $error) { $denied = 'gift-test-access-denied' === $error->getMessage(); }
            $check($denied, 'Unauthorized ' . $method . ' must be blocked.');
        }
        wp_set_current_user($admin[0]->ID);
        $_REQUEST = array('_wpnonce' => 'invalid', 'eva_sent_pdf_nonce' => 'invalid');
        foreach (array('preview', 'sent_pdf', 'save_settings', 'save_course', 'dimensions', 'send') as $method) {
            $denied = false;
            ob_start();
            try { $plugin->gift_admin->$method(); } catch (RuntimeException $error) { $denied = 'gift-test-access-denied' === $error->getMessage(); } finally { ob_end_clean(); }
            $check($denied, 'Invalid nonce must block ' . $method . '.');
        }
        $_POST = array('order_id' => $large_order->get_id(), 'item_id' => $item->get_id());
        $_REQUEST = array('eva_sent_pdf_nonce' => wp_create_nonce('eva_sent_gift_pdf_' . $item->get_id()));
        $denied = false;
        try { $plugin->gift_admin->sent_pdf(); } catch (RuntimeException $error) { $denied = 'gift-test-access-denied' === $error->getMessage(); }
        $check($denied, 'An order ID must not unlock an attachment from another order.');
    } finally {
        remove_filter('wp_die_handler', $stop_die, PHP_INT_MAX);
    }
    \WC_Privacy_Erasers::remove_order_personal_data($failed_order);
    $check(false === get_option($failed_pdf_key) && ! $fresh($failed_item)->get_meta(Gift_Delivery::SENT_PDF_META), 'Erasing order personal data must remove saved PDFs and their links.');
    $large_item->delete(true);
    $check(false === get_option($large_pdf_key), 'Deleting an order item must remove its saved PDF.');
    $order->delete(true);
    $check(false === get_option($pdf_key), 'Permanently deleting an order must remove its saved PDF.');
    WP_CLI::success('Independent product layouts, PDF dimensions, gift validation, PDFs, checkout, scheduling, payment, manual sends, errors, recovery, privacy, and history passed (' . ($mode ?: 'current storage') . ').');
} finally {
    remove_action('w3tc_flush_post', $capture_cache_purge, 10);
    foreach (array_reverse($orders) as $order) { if ($order->get_id()) { $service->cancel_order_jobs($order->get_id()); $order->delete(true); } }
    foreach (array_reverse($posts) as $id) { 'attachment' === get_post_type($id) ? wp_delete_attachment($id, true) : wp_delete_post($id, true); }
    foreach (array(Voucher_Pdf::OPTION => $saved_vouchers, 'woocommerce_eva_course_gift_settings' => $saved_email_settings, 'woocommerce_eva_course_completed_order_settings' => $saved_completed) as $key => $value) {
        false === $value ? delete_option($key) : update_option($key, $value);
    }
    update_option('timezone_string', $saved_timezone);
    $_POST = $saved_post; $_GET = $saved_get; $_REQUEST = $saved_request;
    WC()->cart = $saved_cart; WC()->session = $saved_session;
    wp_set_current_user($saved_user);
    WC_Admin_Meta_Boxes::$meta_box_errors = $saved_meta_box_errors;
    remove_filter('pre_wp_mail', $capture, PHP_INT_MAX);
    remove_filter('pre_option_woocommerce_custom_orders_table_enabled', $storage_filter);
    remove_filter('pre_option_woocommerce_email_header_image', $header_logo);
    remove_filter('pre_transient_woocommerce_email_header_image', $preview_logo);
}
