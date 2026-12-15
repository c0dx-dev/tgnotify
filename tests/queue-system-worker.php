<?php
if ( PHP_SAPI !== 'cli' || getenv('TGNOTIFY_DB_TEST') !== '1' ) { exit(1); }
require getenv('TGNOTIFY_WP_ROOT').'/wp-load.php';
require_once getenv('TGNOTIFY_SYSTEM_PLUGIN_ROOT').'/tgnotify.php';
[$script,$dir,$name,$action,$value]=$argv;
$plugin=new C0DX_TGNotify();
global $wpdb;
function signal_file(string $file,string $data='1'): void {
    file_put_contents($file.'.tmp',$data);
    rename($file.'.tmp',$file);
}
function barrier(string $path): void {
    $end=microtime(true)+20;
    while(!file_exists($path)){
        if(microtime(true)>$end){throw new RuntimeException('fixture barrier timeout');}
        usleep(10000);
    }
}
function result_value($v) {return is_wp_error($v)?['error'=>$v->get_error_code()]:$v;}
function dispatch($plugin,string $key,string $text='Fixture notification'){
    $m=new ReflectionMethod($plugin,'send_message_to_configured_chats');
    if(PHP_VERSION_ID<80100){$m->setAccessible(true);}
    return $m->invoke($plugin,$text,[],'cf7','submission',hash('sha256',$key));
}
$http=0;
add_filter('pre_http_request',static function($pre,$args,$url)use($dir,$name,$action,$value,&$http){
    global $wpdb;
    if(!str_starts_with($url,'https://api.telegram.org/')){return new WP_Error('offline','Fixture offline');}
    $body=json_decode($args['body'],true,32,JSON_THROW_ON_ERROR);
    ++$http;
    file_put_contents($dir.'/http.jsonl',json_encode(['worker'=>$name,'chat'=>$body['chat_id'],'text'=>$body['text']])."\n",FILE_APPEND|LOCK_EX);
    if(in_array($action,['hold-tick','hold-sync','lost-db'],true)&&$http===(int)$value){
        signal_file($dir.'/'.$name.'.http',(string)$wpdb->get_var('SELECT CONNECTION_ID()'));
        barrier($dir.'/'.$name.'.continue');
    }
    return ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
},PHP_INT_MAX,3);
if(in_array($action,['produce','hold-sync'],true)){
    signal_file($dir.'/'.$name.'.ready');
    barrier($dir.'/'.$name.'.go');
    $r=dispatch($plugin,$action==='hold-sync'?'sync-crash':$value);
}elseif(in_array($action,['tick','hold-tick','lost-db'],true)){
    signal_file($dir.'/'.$name.'.ready');
    barrier($dir.'/'.$name.'.go');
    // Actual public runtime callback, including schema/cron/error containment.
    $plugin->process_message_queue();
    $r=['tick'=>true];
}elseif($action==='clear'){
    $store=C0DX_TGNotify_Queue_Lifecycle::open_runtime();
    if(is_wp_error($store)){throw new RuntimeException($store->get_error_code());}
    $armed=true;
    add_filter('query',static function($sql)use($dir,$name,&$armed){
        if($armed&&str_contains($sql,'SET cancel_requested=1 WHERE active_slot IS NOT NULL')){
            $armed=false;
            signal_file($dir.'/'.$name.'.cutoff');
            barrier($dir.'/'.$name.'.continue');
        }
        return $sql;
    });
    $r=(new C0DX_TGNotify_Queue_Delivery($store))->clear();
}elseif($action==='stale-cron'){
    // Keep an old cron option in this process's cache while another process writes it.
    wp_get_scheduled_event(C0DX_TGNotify_Queue_Cron::HOOK);
    signal_file($dir.'/'.$name.'.ready');
    barrier($dir.'/'.$name.'.go');
    $store=C0DX_TGNotify_Queue_Lifecycle::open_runtime();
    $r=is_wp_error($store)?$store:C0DX_TGNotify_Queue_Lifecycle::ensure_schedule($store);
}elseif($action==='prepare'){
    $r=C0DX_TGNotify_Queue_Lifecycle::prepare();
    $r=$r instanceof C0DX_TGNotify_Queue_Store?true:$r;
}else{throw new RuntimeException('Unknown fixture action');}
signal_file($dir.'/'.$name.'.result',json_encode(['result'=>result_value($r),'http'=>$http],JSON_THROW_ON_ERROR));
