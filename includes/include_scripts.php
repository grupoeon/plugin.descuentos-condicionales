<?php
namespace EON\DISCOUNTS;

if (!defined('ABSPATH')) {
    exit;
}

class Include_scripts
{

    const VERSION = '1.0.0';

    public function __construct()
    {
        // Hooks: admin y front
        \add_action('admin_enqueue_scripts', [$this, 'include_admin_scripts']);
        \add_action('wp_enqueue_scripts', [$this, 'include_front_scripts']);
    }

    private function asset_url($rel)
    {
        return \plugin_dir_url(FILE) . $rel;
    }
    private function asset_ver($rel)
    {
        $file = \plugin_dir_path(FILE) . $rel;
        return \file_exists($file) ? \filemtime($file) : self::VERSION;
    }

    /** Admin */
    public function include_admin_scripts($hook_suffix)
    {

        \wp_register_script(
            'eon-discounts-admin',
            $this->asset_url('assets/js/admin.js'),
            ['jquery'],
            $this->asset_ver('assets/js/admin.js'),
            true // in footer
        );
        \wp_register_style(
            'eon-discounts-admin',
            $this->asset_url('assets/styles/styles.css'),
            [],
            $this->asset_ver('assets/styles/styles.css')
        );
        \wp_localize_script('eon-discounts-admin', 'EON_DISCOUNTS', [
            'ajax_url' => \admin_url('admin-ajax.php'),
            'nonce' => \wp_create_nonce('eon_discounts'),
        ]);

        \wp_enqueue_style('eon-discounts-admin');
        \wp_enqueue_script('eon-discounts-admin');

    }

    /** Frontend */
    public function include_front_scripts()
    {
        \wp_register_style(
            'eon-discounts-front',
            $this->asset_url('assets/styles/styles.css'),
            [],
            $this->asset_ver('assets/styles/styles.css')
        );

        \wp_register_script(
            'eon-discounts-front',
            $this->asset_url('assets/js/front.js'),
            ['jquery'],
            $this->asset_ver('assets/js/front.js'),
            true
        );

        \wp_localize_script('eon-discounts-front', 'EON_DISCOUNTS', [
            'ajax_url' => \admin_url('admin-ajax.php'),
            'nonce' => \wp_create_nonce('eon_discounts'),
        ]);

        \wp_enqueue_style('eon-discounts-front');
        \wp_enqueue_script('eon-discounts-front');
    }
}

new Include_scripts();
