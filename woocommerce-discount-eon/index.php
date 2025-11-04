<?php
/**
 * Plugin Name: ❚ WooCommerce Conditional Discounts
 * Description: Plugin para aplicar descuentos a productos específicos cuando un producto clave está en el carrito
 * Version: 1.0.0
 * Author: Grupo EON
 * Text Domain: wc-conditional-discounts
 * Domain Path: /languages
 * Requires at least: 5.0
 * Tested up to: 6.3
 * WC requires at least: 5.0
 * WC tested up to: 8.0
 */

namespace EON\DISCOUNTS;

const FILE = __FILE__;
const DIR = __DIR__;

// Prevenir acceso directo
if (!defined('ABSPATH')) {
    exit;
}

// Verificar si WooCommerce está activo
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    return;
}

// Incluir archivos del plugin
include_once DIR . '/includes/set_plugin.php';
include_once DIR . '/includes/class-wc-cd-schedule.php';
include_once DIR . '/includes/WC_Conditional_Discounts.php';
include_once DIR . '/includes/include_scripts.php';

register_activation_hook(FILE, array('EON\\DISCOUNTS\\Set_Plugin', 'activate'));
register_deactivation_hook(FILE, array('EON\\DISCOUNTS\\Set_Plugin', 'deactivate'));

new Set_Plugin();
