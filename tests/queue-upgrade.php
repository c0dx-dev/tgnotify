<?php
if(PHP_SAPI!=='cli'||getenv('TGNOTIFY_DB_TEST')!=='1'){exit(1);}
define('TGNOTIFY_UPDATE_CHANNEL','testing');
define('FS_METHOD','direct');
require getenv('TGNOTIFY_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
global $wpdb;
$base='tgnotify/tgnotify.php';
$path=WP_PLUGIN_DIR.'/'.$base;
$zip=getenv('TGNOTIFY_TEST_UPGRADE_ZIP');
$checks=0;
function verify(bool $ok,string $label): void{
    global $checks;
    if(!$ok){throw new RuntimeException($label);}
    ++$checks;echo "PASS: $label\n";
}
function notification_row(): array{
    global $wpdb;
    $table=C0DX_TGNotify_Queue_Schema::table_name();
    $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE event_key=%s",hash('sha256','upgrade-pending')),ARRAY_A);
    if(!is_array($r)){throw new RuntimeException('Pending upgrade fixture missing');}
    return $r;
}
function settings_snapshot(): array{
    $keys=['bot_token','chat_recipients','send_async','parse_mode','cf7_template','order_template','queue_schema_version'];
    return array_map(static fn($k)=>get_option('tgnotify_'.$k),$keys);
}
function report_http(array $args): string{
    return json_decode($args['body'],true,32,JSON_THROW_ON_ERROR)['chat_id'];
}
function accepted(): array{return ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];}
if(($argv[1]??'')==='resume'){
    verify(is_plugin_active($base)&&class_exists('C0DX_TGNotify',false),'updated installed plugin bootstraps automatically');
    $snapshot=json_decode(file_get_contents($argv[2]),true,32,JSON_THROW_ON_ERROR);
    verify(settings_snapshot()===$snapshot['settings'],'fresh process reads unchanged settings after core update');
    verify(notification_row()===$snapshot['row'],'fresh process reads identical pending row');
    verify(C0DX_TGNotify_Queue_Cron::is_scheduled(),'recurrence survives core update');
    $requests=[];
    add_filter('pre_http_request',static function($pre,$args,$url)use(&$requests){
        if(!str_starts_with($url,'https://api.telegram.org/')){return new WP_Error('offline','Offline');}
        $requests[]=report_http($args);return accepted();
    },PHP_INT_MAX,3);
    do_action(C0DX_TGNotify_Queue_Cron::HOOK);
    verify(!$requests,'not-yet-due retry remains delayed after update');
    $r=notification_row();$payload=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);
    $payload['recipients'][1]['next_attempt_at']=1;
    $wpdb->update(C0DX_TGNotify_Queue_Schema::table_name(),['payload'=>json_encode($payload),'next_attempt_at'=>1],['id'=>$r['id']]);
    do_action(C0DX_TGNotify_Queue_Cron::HOOK);
    $r=notification_row();
    verify($requests===['202']&&$r['state']==='terminal'&&$r['payload']===null,'only outstanding recipient delivered after update');
    verify(json_decode($r['safe_result'],true)['outcome']==='success','updated runtime reaches confirmed terminal success');
    echo "Upgrade resume checks passed: $checks\n";
    exit;
}
if(!is_file($zip)||!is_file($path)){throw new RuntimeException('Installable ZIP or installed fixture missing');}
wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0]);
// Test-only transport is installed before activation or any update checks.
$requests=[];$downloaded=0;$replies=[];
$expectedUrl='';$candidateVersion='';
$wporgCode=503;$githubRelease=null;$wporgChecks=0;$githubChecks=0;
add_filter('pre_http_request',static function($pre,$args,$url)use(&$requests,&$downloaded,&$replies,&$expectedUrl,$zip,&$wporgCode,&$githubRelease,&$wporgChecks,&$githubChecks){
    if(str_starts_with($url,'https://api.wordpress.org/plugins/update-check/')){
        ++$wporgChecks;
        return ['response'=>['code'=>$wporgCode],'body'=>json_encode(['plugins'=>new stdClass(),'translations'=>[],'no_update'=>new stdClass()]),'headers'=>[]];
    }
    if(str_starts_with($url,'https://api.github.com/repos/c0dx-dev/tgnotify/releases')&&is_array($githubRelease)){
        ++$githubChecks;
        return ['response'=>['code'=>200],'body'=>json_encode([$githubRelease]),'headers'=>[]];
    }
    if(str_starts_with($url,'https://api.telegram.org/')){
        $requests[]=report_http($args);return array_shift($replies)??accepted();
    }
    if($url===$expectedUrl&&!empty($args['stream'])&&!empty($args['filename'])){
        if(!copy($zip,$args['filename'])){throw new RuntimeException('Fixture stream failed');}
        ++$downloaded;
        return ['response'=>['code'=>200,'message'=>'OK'],'body'=>'','headers'=>[]];
    }
    return new WP_Error('offline','Fixture offline');
},PHP_INT_MAX,3);
$active=activate_plugin($base);
verify(null===$active&&is_plugin_active($base),'activate installed same-schema fixture');
$plugin=new C0DX_TGNotify();
$table=C0DX_TGNotify_Queue_Schema::table_name();
$wpdb->query("DELETE FROM $table");
update_option('tgnotify_bot_token','123456:FakeSecret');
update_option('tgnotify_chat_recipients',C0DX_TGNotify_Recipient_Routing::saved_book([
    ['id'=>'101','label'=>'A','wc'=>true,'cf7'=>true],
    ['id'=>'202','label'=>'B','wc'=>false,'cf7'=>true],
    ['id'=>'303','label'=>'C','wc'=>true,'cf7'=>true],
]));
update_option('tgnotify_send_async',true);
update_option('tgnotify_parse_mode','HTML');
update_option('tgnotify_cf7_template','<b>{form_title}</b>');
update_option('tgnotify_order_template','{order_id}');
$m=new ReflectionMethod($plugin,'send_message_to_configured_chats');
if(PHP_VERSION_ID<80100){$m->setAccessible(true);}
$r=$m->invoke($plugin,'Upgrade fixture',[],'cf7','submission',hash('sha256','upgrade-pending'));
verify(is_array($r)&&!empty($r['queued']),'queue accepts pending notification before upgrade');
$replies=[accepted(),['response'=>['code'=>500],'body'=>'{"ok":false}','headers'=>[]],accepted()];
$plugin->process_message_queue();
verify($requests===['101','202','303'],'partial delivery before upgrade');
$row=notification_row();$payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
verify(array_column($payload['recipients'],'state')===['delivered','retry','delivered'],'recipient state and attempts persisted before upgrade');
$payload['recipients'][1]['next_attempt_at']=time()+300;
$wpdb->update($table,['payload'=>json_encode($payload),'next_attempt_at'=>time()+300],['id'=>$row['id']]);
$snapshot=['row'=>notification_row(),'settings'=>settings_snapshot()];
$event=wp_get_scheduled_event(C0DX_TGNotify_Queue_Cron::HOOK);
verify($event&&$event->schedule===C0DX_TGNotify_Queue_Cron::SCHEDULE,'valid recurring schedule before upgrade');
// Metadata is synthetic and derives from the exact locally built ZIP.
// Download and source validation use the shipped updater, not a bypass.
$archive=new ZipArchive();
if(true!==$archive->open($zip)){throw new RuntimeException('Cannot open upgrade archive');}
$header=$archive->getFromName($base);$archive->close();
if(!preg_match('/^\s*\*\s*Version:\s*([^\r\n]+)$/m',$header,$version)){throw new RuntimeException('Package version not found');}
$candidateVersion=trim($version[1]);
verify(version_compare(get_plugin_data($path,false,false)['Version'],$candidateVersion,'<'),'fixture simulates older same-schema package');
$expectedUrl='https://github.com/c0dx-dev/tgnotify/releases/download/v'.$candidateVersion.'/tgnotify.zip';
$item=(object)['id'=>'https://github.com/c0dx-dev/tgnotify','slug'=>'tgnotify','plugin'=>$base,
    'new_version'=>$candidateVersion,'url'=>'https://github.com/c0dx-dev/tgnotify','package'=>$expectedUrl,
    'requires'=>'6.8','requires_php'=>'8.0','tgnotify_digest'=>hash_file('sha256',$zip),
    'tgnotify_channel'=>'testing','tgnotify_prerelease'=>str_contains($candidateVersion,'-')];
$githubRelease=['tag_name'=>'v'.$candidateVersion,'draft'=>false,'prerelease'=>str_contains($candidateVersion,'-'),
    'published_at'=>'2026-01-01','assets'=>[['name'=>'tgnotify.zip','state'=>'uploaded','digest'=>'sha256:'.hash_file('sha256',$zip),
    'label'=>'wp=6.8;php=8.0','browser_download_url'=>$expectedUrl]]];
delete_site_transient('tgnotify_update_testing_v2');
delete_site_transient('update_plugins');
$offer=C0DX_TGNotify_Updater::check(false,get_plugin_data($path,false,false),$base);
verify(is_array($offer)&&$githubChecks===1,'actual WordPress updater reads available GitHub release');
wp_update_plugins();
verify($wporgChecks>0&&C0DX_TGNotify_Updater::status(get_plugin_data($path,false,false)['Version'])['state']==='available'
    &&!C0DX_TGNotify_Updater::native_offer_available($candidateVersion),'WP.org refusal leaves GitHub available but native offer missing');
$wporgCode=200;
delete_site_transient('update_plugins');
wp_update_plugins();
verify(C0DX_TGNotify_Updater::native_offer_available($candidateVersion)&&$githubChecks===1,'normal WP.org response restores native offer using cached GitHub metadata');
function offer_update(object $item): void{
    global $base,$path;
    set_site_transient('update_plugins',(object)['last_checked'=>time(),'checked'=>[$base=>get_plugin_data($path,false,false)['Version']],
        'response'=>[$base=>$item],'no_update'=>[],'translations'=>[]]);
}
function core_bulk_update(): array{
    global $base;
    $skin=new Automatic_Upgrader_Skin();
    $upgrader=new Plugin_Upgrader($skin);
    ob_start();
    try{$result=$upgrader->bulk_upgrade([$base]);}finally{$output=ob_get_clean();}
    return [$result,$skin,$output];
}
// WP 6.8 bulk_upgrade() omits action/type in hook_extra. Prove the real
// downloader refuses a valid ZIP with an incorrect advertised digest.
$oldVersion=get_plugin_data($path,false,false)['Version'];
$bad=clone $item;$bad->tgnotify_digest=str_repeat('0',64);
offer_update($bad);
[$badResult,$badSkin,$badOutput]=core_bulk_update();
verify(is_array($badResult)&&is_wp_error($badResult[$base]??null)&&
    $badResult[$base]->get_error_code()==='tgnotify_update_checksum','actual bulk update rejects mismatched advertised digest');
verify($downloaded===1&&get_plugin_data($path,false,false)['Version']===$oldVersion,'digest refusal leaves installed files untouched');
verify(notification_row()===$snapshot['row']&&settings_snapshot()===$snapshot['settings'],'digest refusal leaves pending queue and settings intact');
// Also prove that a correct digest does not bypass source-version validation.
$bad=clone $item;$bad->new_version='99.0.0-beta.1';
$expectedUrl='https://github.com/c0dx-dev/tgnotify/releases/download/v'.$bad->new_version.'/tgnotify.zip';
$bad->package=$expectedUrl;
offer_update($bad);
[$badResult,$badSkin,$badOutput]=core_bulk_update();
verify(is_array($badResult)&&is_wp_error($badResult[$base]??null)&&
    $badResult[$base]->get_error_code()==='tgnotify_update_package','actual bulk update rejects mismatched package header');
verify($downloaded===2&&get_plugin_data($path,false,false)['Version']===$oldVersion&&notification_row()===$snapshot['row'],'header refusal preserves installed package and pending queue');
$expectedUrl=$item->package;
offer_update($item);
// Bulk update is the normal core path that preserves the active plugin.
[$result,$skin,$output]=core_bulk_update();
if(!is_array($result)||empty($result[$base])||is_wp_error($result[$base])){
    $reason=is_array($result)&&is_wp_error($result[$base]??null)?$result[$base]->get_error_code():'unconfirmed';
    throw new RuntimeException('Core update failed: '.$reason.' '.substr(strip_tags($output),0,1000).' '.json_encode($skin->get_errors()));
}
verify($downloaded===3,'core upgrader downloaded synthetic ZIP through actual verified downloader');
verify(get_plugin_data($path,false,false)['Version']===$candidateVersion,'WordPress replaced installed files with exact candidate version');
verify(is_plugin_active($base),'active plugin preserved by core bulk upgrade');
verify(notification_row()===$snapshot['row'],'pending row preserved byte for byte across package replacement');
verify(settings_snapshot()===$snapshot['settings'],'plugin options preserved across package replacement');
verify(wp_next_scheduled(C0DX_TGNotify_Queue_Cron::HOOK)===$event->timestamp,'recurring schedule preserved across package replacement');
verify(count($requests)===3,'upgrade itself issues no Telegram request');
offer_update($item);
$after=get_site_transient('update_plugins');
verify(!isset($after->response[$base])&&!C0DX_TGNotify_Updater::native_offer_available($candidateVersion),'actual installed header removes stale offer after upgrade in same process');
$snapshotFile=tempnam(sys_get_temp_dir(),'tgnotify-upgrade-');
file_put_contents($snapshotFile,json_encode($snapshot,JSON_THROW_ON_ERROR));
try{
    $proc=proc_open([PHP_BINARY,__FILE__,'resume',$snapshotFile],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc)){throw new RuntimeException('Cannot start fresh updated PHP request');}
    $out=stream_get_contents($pipes[1]);fclose($pipes[1]);
    $err=stream_get_contents($pipes[2]);fclose($pipes[2]);
    echo $out;if($err!==''){fwrite(STDERR,$err);}
    verify(proc_close($proc)===0,'fresh PHP process successfully resumes updated pending queue');
}finally{unlink($snapshotFile);}
wp_cache_flush();
verify(notification_row()['state']==='terminal','resumed terminal result persisted in actual database');
deactivate_plugins($base,true);
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
echo "Upgrade checks passed: $checks\n";
