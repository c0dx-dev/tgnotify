<?php
if(PHP_SAPI!=='cli'||getenv('TGNOTIFY_DB_TEST')!=='1'){exit(1);}
require getenv('TGNOTIFY_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0]);
if(!is_plugin_active('woocommerce/woocommerce.php')){
    update_option('woocommerce_custom_orders_table_enabled','no');
    update_option('woocommerce_custom_orders_table_data_sync_enabled','no');
    $r=activate_plugin('woocommerce/woocommerce.php');
    if(is_wp_error($r)){throw new RuntimeException($r->get_error_code());}
    WC_Install::install();
    if(!defined('WC_VERSION')||WC_VERSION!==getenv('TGNOTIFY_WC_VERSION')){
        throw new RuntimeException('Unexpected WooCommerce version');
    }
    echo 'WooCommerce installed: '.WC_VERSION."\n";
    exit;
}
if(!in_array($argv[1]??'',['cpt','hpos'],true)){throw new RuntimeException('Invalid store mode');}
update_option('woocommerce_custom_orders_table_data_sync_enabled','no');
update_option('woocommerce_custom_orders_table_enabled',$argv[1]==='hpos'?'yes':'no');
update_option('woocommerce_currency','USD');
update_option('woocommerce_default_country','US:CA');
update_option('woocommerce_calc_taxes','no');
update_option('woocommerce_manage_stock','no');
update_option('woocommerce_enable_guest_checkout','yes');
update_option('woocommerce_enable_signup_and_login_from_checkout','no');
update_option('woocommerce_enable_checkout_login_reminder','no');
echo 'Requested order storage: '.$argv[1]."\n";
