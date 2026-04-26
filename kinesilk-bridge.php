<?php
/**
 * Plugin Name: Kinesilk Bridge
 * Description: Integración entre WooCommerce y Kinesilk API REST
 * Version: 1.4.0
 * Author: Kinesilk
 */

if (!defined('ABSPATH')) exit;

define('KINESILK_API_URL',      'http://127.0.0.1:9999/api/v1');
define('KINESILK_API_TOKEN',    get_option('kinesilk_api_token', ''));
define('KINESILK_MIN_DURATION', 15);
define('KINESILK_MAX_DURATION', 480);
define('KINESILK_STEP',         15);

class KinesilkBridge
{
    public function __construct()
    {
        add_action('woocommerce_before_add_to_cart_button', [$this, 'render_slot_picker']);
        add_filter('woocommerce_add_cart_item_data',        [$this, 'add_slot_to_cart'], 10, 2);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'save_slot_to_order'], 10, 4);
        add_action('admin_menu',                            [$this, 'register_settings_page']);
        add_action('admin_init',                            [$this, 'register_settings']);
    }

    public function render_slot_picker(): void
    {
        global $product;
        if (!$product) return;

        $location_ids_raw = get_post_meta($product->get_id(), '_kinesilk_location_ids', true);
        $service_id       = get_post_meta($product->get_id(), '_kinesilk_service_id',   true);

        if (!$location_ids_raw || !$service_id) return;

        $location_ids = array_filter(array_map('trim', explode(',', $location_ids_raw)));
        if (empty($location_ids)) return;

        $default_duration = (int) get_post_meta($product->get_id(), '_kinesilk_default_duration', true) ?: KINESILK_MIN_DURATION;
        $min_duration     = (int) get_post_meta($product->get_id(), '_kinesilk_min_duration',     true) ?: KINESILK_MIN_DURATION;
        $max_duration     = (int) get_post_meta($product->get_id(), '_kinesilk_max_duration',     true) ?: KINESILK_MAX_DURATION;
        $slot_interval    = (int) get_post_meta($product->get_id(), '_kinesilk_slot_interval',    true) ?: KINESILK_STEP;
        $is_fixed         = ($min_duration === $max_duration);

        // Obtener locaciones disponibles desde la API
        $locations = $this->get_locations($location_ids);

        $first_location_id = $location_ids[0];
        $date  = date('Y-m-d');
        $slots = $this->get_available_slots($first_location_id, $service_id, $date, $default_duration, $slot_interval);

        echo '<div class="kinesilk-slot-picker">';

        // ── Selector de locación ──────────────────────────────────
        if (count($locations) === 1) {
            $loc = $locations[0];
            echo '<p style="margin-bottom:10px"><strong>Sucursal:</strong> ' . esc_html($loc['name']) . ' — ' . esc_html($loc['address'] ?? '') . '</p>';
            echo '<input type="hidden" id="kinesilk_location_id" name="kinesilk_location_id" value="' . esc_attr($loc['id']) . '">';
        } else {
            echo '<label for="kinesilk_location_id"><strong>Sucursal:</strong></label>';
            echo '<select id="kinesilk_location_id" name="kinesilk_location_id" style="margin-bottom:10px;display:block">';
            foreach ($locations as $loc) {
                $label = esc_html($loc['name']);
                if (!empty($loc['address'])) $label .= ' — ' . esc_html($loc['address']);
                echo '<option value="' . esc_attr($loc['id']) . '">' . $label . '</option>';
            }
            echo '</select>';
        }

        // ── Selector de fecha ─────────────────────────────────────
        echo '<label for="kinesilk_date"><strong>Fecha:</strong></label>';
        echo '<input type="date" id="kinesilk_date" name="kinesilk_date" min="' . $date . '" value="' . $date . '" style="margin-bottom:10px;display:block">';

        // ── Duración fija o variable ──────────────────────────────
        if ($is_fixed) {
            echo '<p style="margin-bottom:10px"><strong>Duración:</strong> ' . $default_duration . ' minutos</p>';
            echo '<input type="hidden" id="kinesilk_duration" name="kinesilk_duration" value="' . $default_duration . '">';
        } else {
            echo '<label for="kinesilk_duration"><strong>Duración (minutos):</strong></label>';
            echo '<select id="kinesilk_duration" name="kinesilk_duration" style="margin-bottom:10px;display:block">';
            for ($d = $min_duration; $d <= $max_duration; $d += $slot_interval) {
                $selected = ($d === $default_duration) ? ' selected' : '';
                echo "<option value=\"{$d}\"{$selected}>{$d} min</option>";
            }
            echo '</select>';
        }

        // ── Selector de horario ───────────────────────────────────
        echo '<label for="kinesilk_slot"><strong>Horario disponible:</strong></label>';
        echo '<select id="kinesilk_slot" name="kinesilk_slot" required style="margin-bottom:10px;display:block">';
        echo '<option value="">-- Selecciona un horario --</option>';
        foreach ($slots as $slot) {
            $label = date('H:i', strtotime($slot['start'])) . ' - ' . date('H:i', strtotime($slot['end']));
            echo "<option value=\"{$slot['start']}|{$slot['end']}\">{$label}</option>";
        }
        echo '</select>';

        echo '<input type="hidden" name="kinesilk_service_id" value="' . esc_attr($service_id) . '">';
        echo '</div>';

        // ── JavaScript dinámico ───────────────────────────────────
        echo '<script>
        function kinesilkLoadSlots() {
            var location_id   = document.getElementById("kinesilk_location_id").value;
            var date          = document.getElementById("kinesilk_date").value;
            var duration      = document.getElementById("kinesilk_duration").value;
            var slot_interval = ' . $slot_interval . ';
            fetch("' . KINESILK_API_URL . '/available_slots?location_id=" + location_id + "&service_id=' . $service_id . '&start_date=" + date + "&duration_minutes=" + duration + "&slot_interval=" + slot_interval)
            .then(r => r.json())
            .then(data => {
                var select = document.getElementById("kinesilk_slot");
                select.innerHTML = "<option value=\"\">-- Selecciona un horario --</option>";
                (data.data || []).forEach(function(slot) {
                    var label = slot.start.substring(11,16) + " - " + slot.end.substring(11,16);
                    select.innerHTML += "<option value=\"" + slot.start + "|" + slot.end + "\">" + label + "</option>";
                });
            });
        }
        var locEl = document.getElementById("kinesilk_location_id");
        if (locEl && locEl.tagName === "SELECT") {
            locEl.addEventListener("change", kinesilkLoadSlots);
        }
        document.getElementById("kinesilk_date").addEventListener("change", kinesilkLoadSlots);
        document.getElementById("kinesilk_duration") && document.getElementById("kinesilk_duration").addEventListener("change", kinesilkLoadSlots);
        </script>';
    }

    public function add_slot_to_cart(array $cart_item_data, int $product_id): array
    {
        if (!empty($_POST['kinesilk_slot'])) {
            [$start, $end] = explode('|', sanitize_text_field($_POST['kinesilk_slot']));
            $cart_item_data['kinesilk_slot_start']  = $start;
            $cart_item_data['kinesilk_slot_end']    = $end;
            $cart_item_data['kinesilk_location_id'] = sanitize_text_field($_POST['kinesilk_location_id'] ?? '');
            $cart_item_data['kinesilk_service_id']  = sanitize_text_field($_POST['kinesilk_service_id']  ?? '');
            $cart_item_data['kinesilk_duration']    = sanitize_text_field($_POST['kinesilk_duration']    ?? '');
            $cart_item_data['unique_key']           = md5(microtime() . rand());
        }
        return $cart_item_data;
    }

    public function save_slot_to_order($item, $cart_item_key, $values, $order): void
    {
        if (!empty($values['kinesilk_slot_start'])) {
            $item->add_meta_data('_kinesilk_slot_start',       $values['kinesilk_slot_start']);
            $item->add_meta_data('_kinesilk_slot_end',         $values['kinesilk_slot_end']);
            $item->add_meta_data('_kinesilk_location_id',      $values['kinesilk_location_id']);
            $item->add_meta_data('_kinesilk_service_id',       $values['kinesilk_service_id']);
            $item->add_meta_data('_kinesilk_duration_minutes', $values['kinesilk_duration']);
        }
    }

    private function get_locations(array $ids): array
    {
        $all   = [];
        $token = KINESILK_API_TOKEN;
        foreach ($ids as $id) {
            $response = wp_remote_get(KINESILK_API_URL . '/locations/' . intval($id), [
                'timeout' => 10,
                'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
            ]);
            if (!is_wp_error($response)) {
                $body = json_decode(wp_remote_retrieve_body($response), true);
                if (!empty($body['data'])) $all[] = $body['data'];
            }
        }
        return $all;
    }

    private function get_available_slots(string $location_id, string $service_id, string $date, int $duration, int $slot_interval): array
    {
        $url = KINESILK_API_URL
             . "/available_slots"
             . "?location_id={$location_id}"
             . "&service_id={$service_id}"
             . "&start_date={$date}"
             . "&duration_minutes={$duration}"
             . "&slot_interval={$slot_interval}";
        $response = wp_remote_get($url, ['timeout' => 10]);
        if (is_wp_error($response)) return [];
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return $body['data'] ?? [];
    }

    public function register_settings_page(): void
    {
        add_options_page('Kinesilk API', 'Kinesilk', 'manage_options', 'kinesilk', [$this, 'settings_page']);
    }

    public function register_settings(): void
    {
        register_setting('kinesilk_settings', 'kinesilk_api_token');
    }

    public function settings_page(): void
    {
        echo '<div class="wrap"><h1>Kinesilk API Settings</h1>';
        echo '<form method="post" action="options.php">';
        settings_fields('kinesilk_settings');
        echo '<table class="form-table"><tr>';
        echo '<th>API Token</th>';
        echo '<td><input type="text" name="kinesilk_api_token" value="' . esc_attr(get_option('kinesilk_api_token')) . '" size="60"></td>';
        echo '</tr></table>';
        submit_button();
        echo '</form></div>';
    }
}

new KinesilkBridge();