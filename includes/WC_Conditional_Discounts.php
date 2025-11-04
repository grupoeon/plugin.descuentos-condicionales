<?php

namespace EON\DISCOUNTS;

use EON\DISCOUNTS\WC_CD_Schedule;

/**
 * WC_Conditional_Discounts (Multi-activadores con ventanas de vigencia)
 */
class WC_Conditional_Discounts
{
    private static $instance = null;

    public static function get_instance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('init', array($this, 'init'));
    }

    public function init()
    {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));

        // Frontend
        add_action('woocommerce_before_calculate_totals', array($this, 'apply_conditional_discounts'), 20, 1);
        add_action('woocommerce_single_product_summary', array($this, 'maybe_show_discount_badge_single'), 4);
        add_filter('woocommerce_get_price_html', array($this, 'add_discounts_before_price'), 10, 2);

        // Noticias / UI
        add_filter('woocommerce_cart_item_name', array($this, 'add_discount_notice_to_cart_item'), 10, 3);
        add_action('woocommerce_review_order_after_order_total', array($this, 'show_total_discount_summary'));

        // AJAX búsqueda de productos
        add_action('wp_ajax_search_products', array($this, 'ajax_search_products'));
    }

    public function add_discount_notice_to_cart_item($product_name, $cart_item, $cart_item_key)
    {
        // Si no es un producto válido, no mostrar nada.
        if (empty($cart_item['data']) || !($cart_item['data'] instanceof \WC_Product)) {
            return $product_name;
        }

        /** 
         * RE-CHEQUEO EN TIEMPO REAL
         * - Verificamos si hoy hay un grupo activo que aplique a este producto
         * - y si el activador correspondiente está presente en el carrito.
         */
        $product = $cart_item['data'];
        $best = $this->get_best_discount_for_wc_product($product); // usa solo grupos ACTIVOS
        if (!$best) {
            // No hay descuento vigente -> no mostrar aviso, aunque queden flags viejos.
            return $product_name;
        }
        $trigger_id = (int) $best['trigger_id'];
        if (!$this->trigger_in_cart($trigger_id)) {
            // Sin activador presente -> no mostrar aviso.
            return $product_name;
        }

        // Requiere que el descuento realmente se haya aplicado en este cálculo (flags presentes).
        if (empty($cart_item['wc_cd_discount']) || empty($cart_item['wc_cd_discount_amount'])) {
            return $product_name;
        }

        // Construcción del aviso (igual que antes)
        $pct = (float) $cart_item['wc_cd_discount'];
        $discount_amount = (float) $cart_item['wc_cd_discount_amount'];

        $message = sprintf(
            __('🎉 Descuento del %s%% aplicado en 1 unidad: -%s', 'wc-conditional-discounts'),
            number_format_i18n($pct, 0),
            wc_price($discount_amount)
        );
        $notice_style = 'display:block;margin-top:5px;font-size:12px;color:#6b0505;font-weight:600;background:#9600002e;padding:5px 8px;border-radius:4px;border-left:3px solid #640f1f;';

        $product_name .= '<span class="wc-cd-item-discount" style="' . esc_attr($notice_style) . '">' . $message . '</span>';
        return $product_name;
    }

    public function show_total_discount_summary()
    {
        if (!WC()->cart)
            return;

        // Solo considerar ítems con descuento aplicado y que SIGAN siendo válidos ahora
        $total_discount = 0;
        foreach (WC()->cart->get_cart() as $cart_item) {
            if (empty($cart_item['data']) || !($cart_item['data'] instanceof \WC_Product))
                continue;
            if (empty($cart_item['wc_cd_discount_amount']))
                continue;

            $best = $this->get_best_discount_for_wc_product($cart_item['data']);
            if (!$best)
                continue;
            if (!$this->trigger_in_cart((int) $best['trigger_id']))
                continue;

            $total_discount += (float) $cart_item['wc_cd_discount_amount'];
        }
        if ($total_discount <= 0)
            return;

        ?>
        <style>
            .wc-cd-total-discount-row {
                background: #f0fdf4 !important;
                border-top: 2px solid #640f1f !important;
            }

            .wc-cd-total-discount-row th {
                font-weight: 700 !important;
                color: #065f46 !important;
            }
        </style>
        <?php
    }

    /* --------------------------------------------------------------------- */
    /* Helpers de configuración                                              */
    /* --------------------------------------------------------------------- */

    /**
     * Devuelve la configuración (soporta formato viejo) y preserva campos de ventana si existen.
     * Estructura final por grupo:
     * [ 'trigger_product_id' => int, 'discount_rules' => [ ['product_id'=>int,'percentage'=>float], ... ],
     *   'start_at' => string|null (datetime-local), 'end_at' => string|null (datetime-local) ]
     */
    private function get_groups_setting(): array
    {
        $settings = get_option('wc_conditional_discounts_settings', []);

        // Formato nuevo
        if (!empty($settings['groups']) && is_array($settings['groups'])) {
            $groups = [];
            foreach ($settings['groups'] as $g) {
                $trigger = intval($g['trigger_product_id'] ?? 0);
                $rules = is_array($g['discount_rules'] ?? null) ? $g['discount_rules'] : [];
                $clean_rules = [];
                foreach ($rules as $r) {
                    $pid = intval($r['product_id'] ?? 0);
                    $pct = floatval($r['percentage'] ?? 0);
                    if ($pid > 0 && $pct > 0 && $pct <= 100) {
                        $clean_rules[] = ['product_id' => $pid, 'percentage' => $pct];
                    }
                }
                if ($trigger > 0 && !empty($clean_rules)) {
                    $groups[] = [
                        'trigger_product_id' => $trigger,
                        'discount_rules' => $clean_rules,
                        'start_at' => $g['start_at'] ?? null,
                        'end_at' => $g['end_at'] ?? null,
                    ];
                }
            }
            return ['groups' => $groups];
        }

        // Compat retro (1 grupo)
        $trigger_id = intval($settings['trigger_product_id'] ?? 0);
        $rules = is_array($settings['discount_rules'] ?? null) ? $settings['discount_rules'] : [];
        if ($trigger_id && !empty($rules)) {
            $clean_rules = [];
            foreach ($rules as $r) {
                $pid = intval($r['product_id'] ?? 0);
                $pct = floatval($r['percentage'] ?? 0);
                if ($pid > 0 && $pct > 0 && $pct <= 100) {
                    $clean_rules[] = ['product_id' => $pid, 'percentage' => $pct];
                }
            }
            return [
                'groups' => [
                    [
                        'trigger_product_id' => $trigger_id,
                        'discount_rules' => $clean_rules,
                        'start_at' => null,
                        'end_at' => null,
                    ]
                ]
            ]
            ;
        }

        return ['groups' => []];
    }

    /**
     * Filtra y devuelve SOLO los grupos activos según WC_CD_Schedule.
     */
    private function get_active_groups(): array
    {
        $cfg = $this->get_groups_setting();
        $groups = $cfg['groups'] ?? [];
        if (empty($groups))
            return [];

        $active = [];
        $now = WC_CD_Schedule::get_now_ts();
        foreach ($groups as $g) {
            if (WC_CD_Schedule::is_group_active($g, $now)) {
                $active[] = $g;
            }
        }
        return $active;
    }

    private function get_rule_maps_per_group(array $groups): array
    {
        $maps = [];
        foreach ($groups as $gi => $g) {
            $map = [];
            foreach (($g['discount_rules'] ?? []) as $r) {
                $pid = intval($r['product_id']);
                $pct = floatval($r['percentage']);
                if ($pid > 0 && $pct > 0 && $pct <= 100) {
                    $map[$pid] = $pct;
                }
            }
            $maps[$gi] = $map;
        }
        return $maps;
    }

    private function get_discount_targets_for_trigger(int $trigger_id): array
    {
        $groups = $this->get_active_groups(); // <-- solo activos
        $targets = [];
        foreach ($groups as $g) {
            if (intval($g['trigger_product_id']) !== $trigger_id)
                continue;
            foreach ($g['discount_rules'] as $r) {
                $pid = intval($r['product_id']);
                $pct = floatval($r['percentage']);
                if ($pid > 0 && $pct > 0 && $pct <= 100) {
                    $p = wc_get_product($pid);
                    if ($p) {
                        $targets[] = [
                            'id' => $pid,
                            'name' => $p->get_name(),
                            'pct' => $pct,
                            'url' => get_permalink($pid),
                        ];
                    }
                }
            }
        }
        return $targets;
    }

    private function trigger_in_cart(?int $trigger_id = null): bool
    {
        if (is_admin() && !defined('DOING_AJAX'))
            return false;
        if (!WC()->cart)
            return false;

        $groups = $this->get_active_groups(); // <-- solo activos
        $trigger_ids = [];
        if ($trigger_id) {
            $trigger_ids = [$trigger_id];
        } else {
            foreach ($groups as $g) {
                $tid = intval($g['trigger_product_id']);
                if ($tid)
                    $trigger_ids[] = $tid;
            }
            $trigger_ids = array_unique($trigger_ids);
        }
        if (empty($trigger_ids))
            return false;

        foreach (WC()->cart->get_cart() as $item) {
            $pid = (int) $item['product_id'];
            $vid = (int) $item['variation_id'];
            if (in_array($pid, $trigger_ids, true) || in_array($vid, $trigger_ids, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mejor descuento para un product_id entre grupos ACTIVOS.
     */
    private function get_best_discount_for_product(int $product_id): ?array
    {
        $groups = $this->get_active_groups(); // <-- solo activos
        if (empty($groups))
            return null;

        $maps = $this->get_rule_maps_per_group($groups);
        $best = null;
        foreach ($maps as $gi => $map) {
            if (isset($map[$product_id])) {
                $pct = (float) $map[$product_id];
                if (!$best || $pct > $best['pct']) {
                    $best = [
                        'pct' => $pct,
                        'group_index' => $gi,
                        'trigger_id' => (int) $groups[$gi]['trigger_product_id']
                    ];
                }
            }
        }
        return $best;
    }

    private function get_best_discount_for_wc_product(\WC_Product $product): ?array
    {
        $pid = (int) $product->get_id();
        $best = $this->get_best_discount_for_product($pid);

        if (!$best && $product->is_type('variation')) {
            $parent_id = (int) $product->get_parent_id();
            if ($parent_id) {
                $best = $this->get_best_discount_for_product($parent_id);
            }
        }
        return $best;
    }

    /* --------------------------------------------------------------------- */
    /* UI en precios / PDP                                                   */
    /* --------------------------------------------------------------------- */

    public function add_discounts_before_price($price_html, $product)
    {
        if (is_admin() && !defined('DOING_AJAX'))
            return $price_html;
        if (!$product instanceof \WC_Product)
            return $price_html;

        $groups = $this->get_active_groups(); // <-- solo activos
        $pid = (int) $product->get_id();

        // 1) Si estamos en la ficha del activador, mostrar targets (solo de grupos activos)
        foreach ($groups as $g) {
            $trigger_id = (int) $g['trigger_product_id'];
            if ($trigger_id && $pid === $trigger_id) {
                $targets = $this->get_discount_targets_for_trigger($trigger_id);
                if (!empty($targets)) {
                    $parts = [];
                    foreach ($targets as $t) {
                        $label = sprintf('%s (%s%%)', esc_html($t['name']), esc_html(number_format_i18n($t['pct'], 0)));
                        if (!empty($t['url'])) {
                            $label = sprintf('<a href="%s">%s</a>', esc_url($t['url']), $label);
                        }
                        $parts[] = $label;
                    }
                    $list = implode(', ', $parts);
                    $msg = sprintf(
                        wp_kses_post(__('¡Con este producto obtenés descuentos en: %s al finalizar la compra!', 'wc-conditional-discounts')),
                        $list
                    );
                    $note = '<span class="wc-cd-price-note" style="display:block;margin-bottom:6px;font-weight:600;font-size:13px;background:#eae6f7;border:1px solid #b7ead3;color:#2a0365;border-radius:6px;padding:6px 10px;">' . $msg . '</span>';
                    $price_html = $note . $price_html;
                }
            }
        }

        // 2) Caso normal: si el producto tiene descuento en algún grupo activo, avisar
        $best = $this->get_best_discount_for_wc_product($product);
        if (!$best)
            return $price_html;

        $trigger_id = $best['trigger_id'];
        $pct = (float) $best['pct'];
        $trigger = $trigger_id ? wc_get_product($trigger_id) : null;
        $trigger_name = $trigger ? $trigger->get_name() : __('producto destacado', 'wc-conditional-discounts');
        $trigger_link = $trigger_id ? get_permalink($trigger_id) : '';

        if ($this->trigger_in_cart($trigger_id)) {
            $msg = sprintf(
                esc_html__('¡Descuento de %s%% en 1 unidad de este producto gracias a "%s" al finalizar la compra!', 'wc-conditional-discounts'),
                esc_html(number_format_i18n($pct, 2)),
                esc_html($trigger_name)
            );
        } else {
            $cta = '';
            if ($trigger_link) {
                $cta = ' ' . sprintf(
                    wp_kses_post(__('Agregá <a href="%s">%s</a> para obtenerlo.', 'wc-conditional-discounts')),
                    esc_url($trigger_link),
                    esc_html($trigger_name)
                );
            }
            $msg = sprintf(
                esc_html__('Podés obtener %s%% OFF al finalizar la compra en 1 unidad de este producto', 'wc-conditional-discounts'),
                esc_html(number_format_i18n($pct, 2))
            ) . $cta;
        }

        $note = '<span class="wc-cd-price-note" style="display:block;margin-bottom:6px;font-weight:600;font-size:13px;background:#cfdefff5;border:1px solid #a3d6ffff;color:#775a00;border-radius:6px;padding:6px 10px;">' . $msg . '</span>';
        return $note . $price_html;
    }

    private function render_discount_badge(float $pct): void
    {
        $style = 'display:block;margin:0 0 10px;padding:8px 12px;border-radius:6px;background:#7603102e;color:#056c3e;font-weight:600;font-size:14px;border:1px solid #b7ead3;';
        echo '<div class="wc-cd-discount-note" style="' . esc_attr($style) . '">' .
            sprintf(
                esc_html__('¡Este producto obtiene %s%% de descuento en 1 unidad si añadís el producto destacado al carrito!', 'wc-conditional-discounts'),
                esc_html(number_format_i18n($pct, 2))
            ) .
            '</div>';
    }

    public function maybe_show_discount_badge_single(): void
    {
        if (!is_product())
            return;
        global $product;
        if (!$product instanceof \WC_Product)
            return;

        // Solo si hay algún grupo activo que aplique
        $best = $this->get_best_discount_for_wc_product($product);
        if (!$best)
            return;

        if ($this->trigger_in_cart((int) $best['trigger_id'])) {
            $this->render_discount_badge((float) $best['pct']);
        }
    }

    /* --------------------------------------------------------------------- */
    /* ADMIN                                                                 */
    /* --------------------------------------------------------------------- */

    public function add_admin_menu()
    {
        add_submenu_page(
            'woocommerce',
            'Descuentos Condicionales',
            'Descuentos Condicionales',
            'manage_woocommerce',
            'wc-conditional-discounts',
            array($this, 'admin_page')
        );
    }

    public function register_settings()
    {
        register_setting('wc_conditional_discounts_group', 'wc_conditional_discounts_settings');
    }

    public function enqueue_admin_scripts($hook)
    {
        if ('woocommerce_page_wc-conditional-discounts' !== $hook)
            return;

        wp_enqueue_script('jquery');
        wp_enqueue_script('select2', 'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js', array('jquery'), '4.1.0', true);
        wp_enqueue_style('select2', 'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css', array(), '4.1.0');

        wp_localize_script('jquery', 'wc_conditional_discounts_ajax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wc_conditional_discounts_nonce')
        ));
    }

    public function admin_page()
    {
        $normalized = $this->get_groups_setting();
        $groups = $normalized['groups'];

        // Guardar
        if (isset($_POST['submit'])) {
            check_admin_referer('wc_conditional_discounts_save');

            $new_groups = [];
            if (!empty($_POST['groups']) && is_array($_POST['groups'])) {
                foreach ($_POST['groups'] as $gi => $g) {
                    $trigger_id = intval(sanitize_text_field($g['trigger_product_id'] ?? 0));
                    $product_ids = isset($g['product_ids']) ? array_map('sanitize_text_field', (array) $g['product_ids']) : [];
                    $percentages = isset($g['discount_percentages']) ? array_map('floatval', (array) $g['discount_percentages']) : [];

                    // Campos de ventana (string datetime-local; la validación/normalización la hace WC_CD_Schedule)
                    $start_at = isset($g['start_at']) ? sanitize_text_field($g['start_at']) : null;
                    $end_at = isset($g['end_at']) ? sanitize_text_field($g['end_at']) : null;

                    $rules = [];
                    for ($i = 0; $i < count($product_ids); $i++) {
                        $pid = intval($product_ids[$i]);
                        $pct = floatval($percentages[$i] ?? 0);
                        if ($pid > 0 && $pct > 0 && $pct <= 100) {
                            $rules[] = ['product_id' => $pid, 'percentage' => $pct];
                        }
                    }
                    if ($trigger_id > 0 && !empty($rules)) {
                        $new_groups[] = [
                            'trigger_product_id' => $trigger_id,
                            'discount_rules' => $rules,
                            'start_at' => $start_at ?: null,
                            'end_at' => $end_at ?: null,
                        ];
                    }
                }
            }

            $to_save = ['groups' => $new_groups];
            update_option('wc_conditional_discounts_settings', $to_save);
            echo '<div class="notice notice-success"><p>Configuración guardada correctamente.</p></div>';
            $groups = $new_groups;
        }
        ?>
        <div class="wrap">
            <h1>Descuentos Condicionales</h1>
            <p>Definí múltiples grupos: cada grupo tiene un <strong>Producto Activador</strong> y una lista de <strong>Reglas de
                    Descuento</strong> (producto + %). También podés programar <strong>Inicio</strong> y <strong>Fin</strong>
                por grupo (hora de Argentina).</p>

            <form method="post" action="">
                <?php wp_nonce_field('wc_conditional_discounts_save'); ?>

                <div id="groups-wrapper">
                    <?php
                    if (empty($groups)) {
                        $groups = [
                            [
                                'trigger_product_id' => '',
                                'discount_rules' => [['product_id' => '', 'percentage' => '']],
                                'start_at' => '',
                                'end_at' => '',
                            ]
                        ];
                    }
                    foreach ($groups as $gi => $g) {
                        $this->render_group_block($gi, $g);
                    }
                    ?>
                </div>

                <p><button type="button" id="add-group" class="button button-primary">Agregar Grupo</button></p>
                <?php submit_button('Guardar Configuración'); ?>
            </form>
        </div>

        <style>
            .cd-group {
                border: 1px solid #ddd;
                padding: 15px;
                border-radius: 6px;
                background: #fafafa;
                margin-bottom: 18px;
            }

            .cd-row {
                background: #f9f9f9;
                border: 1px solid #e5e5e5;
                padding: 12px;
                border-radius: 5px;
                margin: 10px 0;
            }

            .cd-row label {
                font-weight: 600;
                margin-right: 6px;
            }

            .cd-actions {
                text-align: right;
                margin-top: 10px;
            }

            .cd-grid {
                display: grid;
                grid-template-columns: 1fr 1fr 1fr 120px;
                gap: 12px;
                align-items: end;
            }

            .cd-grid label {
                display: block;
                font-weight: 600;
                margin-bottom: 4px;
            }

            .cd-field {
                display: flex;
                flex-direction: column;
            }
        </style>
        <script>
            jQuery(function ($) {
                let groupIndex = <?php echo count($groups); ?>;

                function initSelect2($ctx) {
                    $ctx.find('.wc-cd-trigger-select').select2({
                        placeholder: 'Buscá el producto activador…',
                        allowClear: true,
                        width: 'resolve',
                        ajax: {
                            url: wc_conditional_discounts_ajax.ajax_url,
                            dataType: 'json',
                            delay: 250,
                            data: params => ({
                                action: 'search_products',
                                nonce: wc_conditional_discounts_ajax.nonce,
                                search: params.term || ''
                            }),
                            processResults: data => ({ results: data })
                        }
                    });
                    $ctx.find('.wc-cd-product-select').select2({
                        placeholder: 'Buscá un producto…',
                        allowClear: true,
                        width: 'resolve',
                        ajax: {
                            url: wc_conditional_discounts_ajax.ajax_url,
                            dataType: 'json',
                            delay: 250,
                            data: params => ({
                                action: 'search_products',
                                nonce: wc_conditional_discounts_ajax.nonce,
                                search: params.term || ''
                            }),
                            processResults: data => ({ results: data })
                        }
                    });
                }

                initSelect2($(document));

                $('#add-group').on('click', function () {
                    const tpl = <?php echo json_encode($this->get_group_block_template_js()); ?>;
                    const html = tpl.replace(/__GI__/g, groupIndex);
                    const $node = $(html).appendTo('#groups-wrapper');
                    initSelect2($node);
                    groupIndex++;
                });

                $(document).on('click', '.cd-remove-group', function () {
                    if (confirm('¿Eliminar este grupo?')) {
                        $(this).closest('.cd-group').remove();
                    }
                });

                $(document).on('click', '.cd-add-rule', function () {
                    const $grp = $(this).closest('.cd-group');
                    const gi = $grp.data('gi');
                    const tpl = `
                        <div class="cd-row">
                            <label>Producto:</label>
                            <select name="groups[${gi}][product_ids][]" class="wc-cd-product-select" style="width: 300px"></select>
                            <label style="margin-left:12px;">% Descuento:</label>
                            <input type="number" name="groups[${gi}][discount_percentages][]" placeholder="Ej: 15" min="0" max="100" step="0.01" style="width:110px;" />
                            <span>%</span>
                            <button type="button" class="button cd-remove-rule" style="margin-left:15px;">Eliminar</button>
                        </div>`;
                    const $row = $(tpl).appendTo($grp.find('.cd-rules'));
                    initSelect2($row);
                });

                $(document).on('click', '.cd-remove-rule', function () {
                    $(this).closest('.cd-row').remove();
                });
            });
        </script>
        <?php
    }

    private function get_group_block_template_js(): string
    {
        ob_start();
        $this->render_group_block('__GI__', [
            'trigger_product_id' => '',
            'discount_rules' => [['product_id' => '', 'percentage' => '']],
            'start_at' => '',
            'end_at' => '',
        ]);
        return ob_get_clean();
    }

    private function render_group_block($gi, $group)
    {
        $trigger_id = intval($group['trigger_product_id'] ?? 0);
        $rules = $group['discount_rules'] ?? [];
        if (empty($rules))
            $rules = [['product_id' => '', 'percentage' => '']];

        // Normalizar a formato datetime-local (YYYY-MM-DDTHH:MM)
        $start_at = isset($group['start_at']) ? WC_CD_Schedule::to_datetime_local_value($group['start_at']) : '';
        $end_at = isset($group['end_at']) ? WC_CD_Schedule::to_datetime_local_value($group['end_at']) : '';

        $trigger_opt = '';
        if ($trigger_id > 0 && ($p = wc_get_product($trigger_id))) {
            $trigger_opt = sprintf(
                '<option value="%d" selected>%s (ID: %d)</option>',
                $trigger_id,
                esc_html($p->get_name()),
                $trigger_id
            );
        }
        ?>
        <div class="cd-group" data-gi="<?php echo esc_attr($gi); ?>">
            <div class="cd-grid">
                <div class="cd-field">
                    <label>Producto Activador (ID):</label>
                    <select name="groups[<?php echo esc_attr($gi); ?>][trigger_product_id]" class="wc-cd-trigger-select"
                        style="width: 100%">
                        <?php echo $trigger_opt; ?>
                    </select>
                </div>

                <div class="cd-field">
                    <label>Inicio (hora de Argentina)</label>
                    <input type="datetime-local" name="groups[<?php echo esc_attr($gi); ?>][start_at]"
                        value="<?php echo esc_attr($start_at); ?>" />
                </div>

                <div class="cd-field">
                    <label>Fin (hora de Argentina)</label>
                    <input type="datetime-local" name="groups[<?php echo esc_attr($gi); ?>][end_at]"
                        value="<?php echo esc_attr($end_at); ?>" />
                </div>

                <div class="cd-field" style="align-self:center;">
                    <button type="button" class="button-link-delete cd-remove-group" style="margin-top:18px;">Eliminar
                        grupo</button>
                </div>
            </div>

            <h3 style="margin-top:10px;">Reglas de Descuento</h3>
            <div class="cd-rules">
                <?php foreach ($rules as $r):
                    $pid = intval($r['product_id'] ?? 0);
                    $pct = esc_attr($r['percentage'] ?? '');
                    $prod_opt = '';
                    if ($pid > 0 && ($pp = wc_get_product($pid))) {
                        $prod_opt = sprintf(
                            '<option value="%d" selected>%s (ID: %d)</option>',
                            $pid,
                            esc_html($pp->get_name()),
                            $pid
                        );
                    }
                    ?>
                    <div class="cd-row">
                        <label>Producto:</label>
                        <select name="groups[<?php echo esc_attr($gi); ?>][product_ids][]" class="wc-cd-product-select"
                            style="width: 300px">
                            <?php echo $prod_opt; ?>
                        </select>

                        <label style="margin-left:12px;">% Descuento:</label>
                        <input type="number" name="groups[<?php echo esc_attr($gi); ?>][discount_percentages][]"
                            value="<?php echo $pct; ?>" placeholder="Ej: 15" min="0" max="100" step="0.01" style="width:110px;" />
                        <span>%</span>
                        <button type="button" class="button cd-remove-rule" style="margin-left:15px;">Eliminar</button>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="cd-actions">
                <button type="button" class="button cd-add-rule">Agregar Regla</button>
            </div>
        </div>
        <?php
    }

    /* --------------------------------------------------------------------- */
    /* Lógica de descuentos                                                  */
    /* --------------------------------------------------------------------- */

    public function apply_conditional_discounts($cart)
    {
        if (is_admin() && !defined('DOING_AJAX'))
            return;
        if (did_action('woocommerce_before_calculate_totals') >= 2)
            return;

        // 1) SIEMPRE restaurar precios base y limpiar flags,
        //    aunque no haya grupos activos. Así evitamos que
        //    queden descuentos "pegados" cuando vence la promo.
        foreach ($cart->get_cart() as $cart_item_key => &$item) {
            $this->restore_base_price_and_clear_flags($item);
        }
        unset($item);

        // 2) Tomar sólo los grupos activos EN ESTE MOMENTO (hora AR)
        $groups = $this->get_active_groups();
        if (empty($groups))
            return; // nada que aplicar

        // 3) Detectar presencia de activadores por grupo (booleano)
        $has_trigger = []; // [ gi => true|false ]
        foreach ($groups as $gi => $g) {
            $trigger_id = (int) ($g['trigger_product_id'] ?? 0);
            if (!$trigger_id) {
                $has_trigger[$gi] = false;
                continue;
            }
            $present = false;
            foreach ($cart->get_cart() as $item) {
                $pid = (int) $item['product_id'];
                $vid = (int) $item['variation_id'];
                if ($pid === $trigger_id || $vid === $trigger_id) {
                    $present = true;
                    break;
                }
            }
            $has_trigger[$gi] = $present;
        }

        // 4) Buscar mejores descuentos por ítem entre grupos ACTIVOS con activador presente
        $maps = $this->get_rule_maps_per_group($groups);
        $best_discounts = []; // [ cart_item_key => ['gi' => gi, 'pct' => pct] ]
        foreach ($cart->get_cart() as $cart_item_key => $item) {
            $product = $item['data'];
            if (!$product instanceof \WC_Product)
                continue;

            $pid = (int) $item['product_id'];
            $vid = (int) $item['variation_id'];

            $best_for_item = null;
            foreach ($maps as $gi => $map) {
                if (empty($has_trigger[$gi]))
                    continue;

                $match_pct = null;
                if ($vid > 0 && isset($map[$vid]))
                    $match_pct = (float) $map[$vid];
                elseif (isset($map[$pid]))
                    $match_pct = (float) $map[$pid];

                if ($match_pct !== null && $match_pct > 0) {
                    if (!$best_for_item || $match_pct > $best_for_item['pct']) {
                        $best_for_item = ['gi' => $gi, 'pct' => $match_pct];
                    }
                }
            }
            if ($best_for_item)
                $best_discounts[$cart_item_key] = $best_for_item;
        }

        // 5) Aplicar descuentos (1 unidad por ítem elegible)
        $applied_count = 0;
        foreach ($best_discounts as $cart_item_key => $disc_info) {
            $gi = $disc_info['gi'];
            $pct = (float) $disc_info['pct'];

            if (empty($has_trigger[$gi]))
                continue;

            $item = &$cart->cart_contents[$cart_item_key];
            $product = $item['data'];
            $quantity = (int) $item['quantity'];

            if (!isset($item['wc_cd_base_price'])) {
                // Guardamos el precio actual como base la primera vez que aplicamos.
                $item['wc_cd_base_price'] = (float) $product->get_price();
            }
            $base_price = (float) $item['wc_cd_base_price'];

            $discount_amount = $base_price * ($pct / 100);
            $discounted_unit_price = $base_price - $discount_amount;

            $total_price = $discounted_unit_price + ($base_price * max(0, $quantity - 1));
            $average_price = $total_price / max(1, $quantity);

            $product->set_price($average_price);

            $item['wc_cd_discount'] = $pct;
            $item['wc_cd_discount_amount'] = $discount_amount;

            $trigger_id = (int) $groups[$gi]['trigger_product_id'];
            $trigger_product = wc_get_product($trigger_id);
            $trigger_name = $trigger_product ? $trigger_product->get_name() : __('producto destacado', 'wc-conditional-discounts');

            $item['wc_cd_note'] = sprintf(
                __('Descuento de %s%% aplicado en 1 unidad (-%s) gracias a "%s"', 'wc-conditional-discounts'),
                number_format_i18n($pct, 2),
                wc_price($discount_amount),
                $trigger_name
            );

            $applied_count++;
        }
        unset($item);

        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("Total descuentos aplicados: $applied_count");
        }
    }


    private function restore_base_price_and_clear_flags(array &$item): void
    {
        if (isset($item['wc_cd_base_price'])) {
            $item['data']->set_price((float) $item['wc_cd_base_price']);
        }
        unset($item['wc_cd_discount'], $item['wc_cd_discount_amount'], $item['wc_cd_note']);
    }

    /* --------------------------------------------------------------------- */
    /* AJAX                                                                  */
    /* --------------------------------------------------------------------- */

    public function ajax_search_products()
    {
        check_ajax_referer('wc_conditional_discounts_nonce', 'nonce');

        $search_term = isset($_REQUEST['search']) ? sanitize_text_field($_REQUEST['search']) : '';
        $products = wc_get_products(array(
            'limit' => 10,
            'status' => 'publish',
            's' => $search_term,
        ));

        $results = array();
        foreach ($products as $product) {
            $results[] = array(
                'id' => $product->get_id(),
                'text' => sprintf('%s (ID: %d)', $product->get_name(), $product->get_id())
            );
        }
        wp_send_json($results);
    }
}

// Inicializar
WC_Conditional_Discounts::get_instance();
