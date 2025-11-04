<?php
namespace EON\DISCOUNTS;

if (!defined('ABSPATH')) {
    exit;
}

class Set_Plugin {

    public function __construct()
    {
        // Aquí puedes inicializar hooks si hace falta
    }

    /**
     * Lógica al activar el plugin
     */
    public static function activate()
    {
        if (!class_exists('WooCommerce')) {
            deactivate_plugins(plugin_basename(FILE));
            wp_die('Este plugin requiere WooCommerce para funcionar.');
        }
    }

    /**
     * Lógica al desactivar el plugin
     */
    public static function deactivate()
    {
        // Limpiar configuraciones
        delete_option('wc_conditional_discounts_settings');

        // Limpiar sesiones con descuentos aplicados
        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_wc_session_%' AND option_value LIKE '%conditional_discount_info%'");

        // Limpiar caché
        wp_cache_flush();
    }
}
