<?php
// Test-only mu-plugin for the disposable WordPress cron subprocess.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' || ! defined( 'ABSPATH' ) ) { exit( 1 ); }
$root=getenv('TGNOTIFY_FIXTURE_PLUGIN_ROOT');
foreach (['queue-schema','recipient-routing','queue-store','telegram-transport','queue-delivery','queue-cron'] as $part) {
    require_once $root.'/includes/'.$part.'.php';
}
add_filter('pre_http_request',static function($pre,$args,$url){
    if(str_starts_with($url,'https://api.telegram.org/')){
        return ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
    }
    return new WP_Error('offline','Test is offline');
},PHP_INT_MAX,3);
C0DX_TGNotify_Queue_Cron::register(static function(){
    $store=C0DX_TGNotify_Queue_Store::open();
    if(is_wp_error($store)){throw new RuntimeException($store->get_error_code());}
    $r=(new C0DX_TGNotify_Queue_Delivery($store))->run_async();
    if(is_wp_error($r)){throw new RuntimeException($r->get_error_code());}
});
