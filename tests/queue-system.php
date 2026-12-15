<?php
if(PHP_SAPI!=='cli'||getenv('TGNOTIFY_DB_TEST')!=='1'){exit(1);}
require getenv('TGNOTIFY_WP_ROOT').'/wp-load.php';
$source=realpath(__DIR__.'/../tgnotify');
putenv('TGNOTIFY_SYSTEM_PLUGIN_ROOT='.$source);
require $source.'/tgnotify.php';
$plugin=new C0DX_TGNotify();
global $wpdb;
$table=C0DX_TGNotify_Queue_Schema::table_name();
$checks=0;
$dir=sys_get_temp_dir().'/tgnotify-system-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$children=[];
function verify(bool $ok,string $label): void{
    global $checks;
    if(!$ok){throw new RuntimeException($label);}
    ++$checks;echo "PASS: $label\n";
}
function wait_file(string $file): void{
    $end=microtime(true)+25;
    while(!file_exists($file)){
        if(microtime(true)>$end){throw new RuntimeException('Missing fixture signal: '.basename($file));}
        usleep(10000);
    }
}
function start_child(string $name,string $action,string $value=''): void{
    global $dir,$children;
    $p=proc_open([PHP_BINARY,__DIR__.'/queue-system-worker.php',$dir,$name,$action,$value],
        [0=>['file','/dev/null','r'],1=>['file',$dir.'/'.$name.'.out','w'],2=>['file',$dir.'/'.$name.'.err','w']],$pipes);
    if(!is_resource($p)){throw new RuntimeException('Cannot start process');}
    $children[$name]=$p;
}
function go(string $name): void{global $dir;wait_file($dir.'/'.$name.'.ready');touch($dir.'/'.$name.'.go');}
function join_child(string $name): array{
    global $dir,$children;
    wait_file($dir.'/'.$name.'.result');
    $code=proc_close($children[$name]);unset($children[$name]);
    if($code!==0){throw new RuntimeException('Child failed: '.$name);}
    return json_decode(file_get_contents($dir.'/'.$name.'.result'),true,32,JSON_THROW_ON_ERROR);
}
function kill_child(string $name): void{
    global $children;
    proc_terminate($children[$name],9);
    proc_close($children[$name]);unset($children[$name]);
}
function refresh_options(): void{wp_cache_flush();} // Fixture only; do not hide production stale-cache races.
function row_for(string $key): array{
    global $wpdb,$table;
    $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE event_key=%s",hash('sha256',$key)),ARRAY_A);
    if(!is_array($row)){throw new RuntimeException('Missing row '.$key);}
    return $row;
}
function active(): int{global $wpdb,$table;return (int)$wpdb->get_var("SELECT COUNT(active_slot) FROM $table");}
function submit(string $key,string $text='Fixture notification'){
    global $plugin;
    $m=new ReflectionMethod($plugin,'send_message_to_configured_chats');
    if(PHP_VERSION_ID<80100){$m->setAccessible(true);}
    return $m->invoke($plugin,$text,[],'cf7','submission',hash('sha256',$key));
}
function store(): C0DX_TGNotify_Queue_Store{
    $s=C0DX_TGNotify_Queue_Lifecycle::open_runtime();
    if(is_wp_error($s)){throw new RuntimeException($s->get_error_code());}
    return $s;
}
function reset_fixture(bool $async=true): void{
    global $wpdb,$table,$dir;
    refresh_options();
    $wpdb->query("DELETE FROM $table");
    wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
    delete_transient('tgnotify_queue');delete_transient('tgnotify_queue_lock');
    delete_transient('tgnotify_schedule_repair_v1');
    update_option('tgnotify_bot_token','123456:FakeSecret');
    update_option('tgnotify_chat_recipients',C0DX_TGNotify_Recipient_Routing::saved_book([
        ['id'=>'101','label'=>'A','wc'=>true,'cf7'=>true],
        ['id'=>'202','label'=>'B','wc'=>true,'cf7'=>true],
        ['id'=>'303','label'=>'C','wc'=>true,'cf7'=>true],
    ]));
    update_option('tgnotify_send_async',$async);
    update_option('tgnotify_parse_mode','HTML');
    update_option('tgnotify_cf7_template','{form_title}');
    update_option('tgnotify_order_template','{order_id}');
    $r=C0DX_TGNotify_Queue_Lifecycle::prepare();
    if(is_wp_error($r)){throw new RuntimeException($r->get_error_code());}
    file_put_contents($dir.'/http.jsonl','');
}
function logs(): array{
    global $dir;
    $lines=file($dir.'/http.jsonl',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
    return array_map(static fn($v)=>json_decode($v,true,32,JSON_THROW_ON_ERROR),$lines);
}
function chats(): array{return array_column(logs(),'chat');}
function expire_leases(): void{
    global $wpdb,$table;
    // Simulated clock expiry; do not wait two real minutes.
    $wpdb->query("UPDATE $table SET lease_until=1 WHERE lease_owner IS NOT NULL");
}
function terminal(string $key,string $outcome): bool{
    $r=row_for($key);
    $d=json_decode($r['safe_result']??'',true);
    return $r['state']==='terminal'&&$r['payload']===null&&$r['active_slot']===null&&($d['outcome']??null)===$outcome;
}
function measure(callable $fn): array{
    global $wpdb;
    if(function_exists('memory_reset_peak_usage')){memory_reset_peak_usage();}
    // Questions counts server statements from both wpdb and the direct
    // transaction boundary probe. The second SHOW itself adds one statement.
    $start=(int)$wpdb->get_row("SHOW SESSION STATUS LIKE 'Questions'",ARRAY_N)[1];
    if(function_exists('memory_reset_peak_usage')){memory_reset_peak_usage();}
    $mem=memory_get_usage(false);$queries=$wpdb->num_queries;$t=hrtime(true);
    $fn();
    $ms=round((hrtime(true)-$t)/1e6,2);
    $wpQueries=$wpdb->num_queries-$queries;
    $peak=memory_get_peak_usage(false);
    $allocated=memory_get_peak_usage(true);
    $end=(int)$wpdb->get_row("SHOW SESSION STATUS LIKE 'Questions'",ARRAY_N)[1];
    return ['ms'=>$ms,'wpdb_queries'=>$wpQueries,'session_statements'=>max(0,$end-$start-1),
        'php_used_baseline_bytes'=>$mem,'php_used_peak_delta_bytes'=>max(0,$peak-$mem),
        'php_allocated_peak_bytes'=>$allocated];
}
add_filter('pre_http_request',static function($pre,$args,$url){
    global $dir;
    if(!str_starts_with($url,'https://api.telegram.org/')){return new WP_Error('offline','Fixture offline');}
    $body=json_decode($args['body'],true,32,JSON_THROW_ON_ERROR);
    file_put_contents($dir.'/http.jsonl',json_encode(['worker'=>'parent','chat'=>$body['chat_id'],'text'=>$body['text']])."\n",FILE_APPEND|LOCK_EX);
    return ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
},PHP_INT_MAX,3);
try{
    reset_fixture();
    // Two actual facade producers sharing one event key, followed by simultaneous worker and new admission.
    start_child('p1','produce','same');start_child('p2','produce','same');
    wait_file($dir.'/p1.ready');wait_file($dir.'/p2.ready');go('p1');go('p2');
    $r1=join_child('p1')['result'];$r2=join_child('p2')['result'];
    verify((int)!empty($r1['queued'])+(int)!empty($r2['queued'])===1&&(int)!empty($r1['duplicate'])+(int)!empty($r2['duplicate'])===1,'concurrent facade admissions deduplicate same event');
    verify(active()===1&&!logs(),'exactly one durable row and no immediate async HTTP');
    start_child('w1','hold-tick','1');go('w1');wait_file($dir.'/w1.http');
    $during=row_for('same');
    verify($during['state']==='processing'&&json_decode($during['payload'],true)['recipients'][0]['state']==='in_flight','real child owns in-flight checkpoint');
    start_child('w2','tick');go('w2');$other=join_child('w2');
    verify($other['http']===0&&count(logs())===1,'concurrent runtime worker cannot send while lease owned');
    start_child('p3','produce','during-worker');go('p3');$new=join_child('p3')['result'];
    verify(!empty($new['queued'])&&active()===2,'new facade admission succeeds during live worker');
    touch($dir.'/w1.continue');join_child('w1');
    $plugin->process_message_queue();
    verify(terminal('same','success')&&terminal('during-worker','success')&&count(logs())===6,'worker plus producer drain without loss or duplicate HTTP');

    // Actual process killed after one recipient committed and a second in flight.
    reset_fixture();
    verify(!empty(submit('crash')['queued']),'crash fixture accepted');
    start_child('crash','hold-tick','2');go('crash');wait_file($dir.'/crash.http');
    $p=json_decode(row_for('crash')['payload'],true);
    verify(array_column($p['recipients'],'state')===['delivered','in_flight','pending'],'first receipt committed before process death');
    kill_child('crash');
    verify(chats()===['101','202']&&row_for('crash')['state']==='processing','SIGKILL leaves durable partial state');
    $plugin->process_message_queue();
    verify(count(logs())===2,'live lease prevents premature crash recovery');
    expire_leases();
    $plugin->process_message_queue();
    verify(chats()===['101','202','202','303'],'recovery retries ambiguous recipient only, then outstanding');
    verify(terminal('crash','success'),'recovered crash terminal scrub');
    
    reset_fixture(false);
    start_child('sync','hold-sync','1');go('sync');wait_file($dir.'/sync.http');kill_child('sync');
    verify(row_for('sync-crash')['mode']==='sync'&&count(logs())===1,'real sync producer killed during HTTP');
    expire_leases();$plugin->process_message_queue();
    $s=row_for('sync-crash');
    verify($s['state']==='terminal'&&$s['safe_result']==='abandoned_unknown'&&$s['payload']===null&&count(logs())===1,'abandoned sync never retried');

    // Clear captures its cutoff before a different process inserts a new notification.
    reset_fixture();
    submit('clear-old');submit('clear-old2');
    start_child('clear','clear');wait_file($dir.'/clear.cutoff');
    start_child('after','produce','after-cutoff');go('after');$a=join_child('after')['result'];
    verify(!empty($a['queued'])&&active()===3,'new event inserted while clear waits after cutoff');
    touch($dir.'/clear.continue');$c=join_child('clear')['result'];
    verify($c['marked']===2&&terminal('clear-old','cancelled')&&terminal('clear-old2','cancelled'),'clear affects only cutoff jobs');
    verify((int)row_for('after-cutoff')['cancel_requested']===0,'new event unaffected by concurrent clear');
    $plugin->process_message_queue();
    verify(terminal('after-cutoff','success')&&count(logs())===3,'new notification delivered after clear');
    
    reset_fixture();
    submit('clear-in-flight');
    start_child('holdclear','hold-tick','1');go('holdclear');wait_file($dir.'/holdclear.http');
    $before=row_for('clear-in-flight');
    $r=(new C0DX_TGNotify_Queue_Delivery(store()))->clear();
    verify($r['marked']===1&&row_for('clear-in-flight')['lease_owner']===$before['lease_owner'],'cross-process clear preserves live owner');
    touch($dir.'/holdclear.continue');join_child('holdclear');
    verify(count(logs())===1&&terminal('clear-in-flight','partial'),'cross-process clear stops further requests but preserves first receipt');

    // Kill the actual worker SQL connection after its pre-HTTP checkpoint.
    reset_fixture();
    submit('lost-connection');
    start_child('lost','lost-db','1');go('lost');wait_file($dir.'/lost.http');
    $thread=trim(file_get_contents($dir.'/lost.http'));
    verify(ctype_digit($thread)&&$wpdb->query('KILL CONNECTION '.(int)$thread)!==false,'actual independent DB session terminated');
    touch($dir.'/lost.continue');join_child('lost');
    verify(count(logs())===1,'connection loss stops further HTTP in failed request');
    $p=json_decode(row_for('lost-connection')['payload'],true);
    verify($p['recipients'][0]['state']==='in_flight'&&$p['recipients'][0]['attempts']===1,'connection loss preserves pre-HTTP durable checkpoint');
    expire_leases();$plugin->process_message_queue();
    verify(terminal('lost-connection','success')&&chats()===['101','101','202','303'],'fresh connection recovers ambiguous recipient without reset');
    
    // Real missing table (not a mock SQL response) and later restoration.
    reset_fixture();
    submit('before-db-outage');$snapshot=row_for('before-db-outage');
    $backup=$table.'_system_backup';
    verify(false!==$wpdb->query("RENAME TABLE $table TO $backup"),'temporarily remove actual queue table');
    try{
        $r=submit('outage-reject');
        verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_schema_missing_table','actual producer refuses missing installed store');
        $plugin->process_message_queue();
        verify(!logs(),'missing queue table causes no HTTP');
    }finally{$wpdb->query("RENAME TABLE $backup TO $table");}
    verify(row_for('before-db-outage')===$snapshot,'restored database preserves accepted notification byte for byte');
    $plugin->process_message_queue();
    verify(terminal('before-db-outage','success'),'normal delivery resumes after database restoration');

    // Capacity and resource profile with real runtime and 3 configured recipients.
    reset_fixture();
    $metrics=[];
    $metrics['idle_tick']=measure(static function()use($plugin){$plugin->process_message_queue();});
    verify(active()===0&&!logs(),'idle tick creates no HTTP or active work');
    verify($metrics['idle_tick']['session_statements']<=20,'idle tick avoids full maintenance SQL path');
    $accepted=0;
    $metrics['burst_200']=measure(static function()use(&$accepted){
        for($i=0;$i<200;++$i){
            $r=submit('burst-'.$i,str_repeat('x',3000));
            if(!is_array($r)||empty($r['queued'])){throw new RuntimeException('Burst admission failed at '.$i);}
            ++$accepted;
        }
    });
    verify($accepted===200&&active()===200&&!logs(),'200 real facade admissions persisted without HTTP');
    $r=submit('burst-overflow');
    verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_queue_full'&&active()===200,'201st actual producer rejected without overwrite');
    $payloadBytes=(int)$wpdb->get_var("SELECT SUM(OCTET_LENGTH(payload)) FROM $table WHERE active_slot IS NOT NULL");
    verify($payloadBytes>600000&&$payloadBytes<=200*65536,'actual stored payload byte budget respected');
    $metrics['payload_bytes']=$payloadBytes;
    $metrics['first_full_tick']=measure(static function()use($plugin){$plugin->process_message_queue();});
    verify(count(logs())===5,'worker request budget under full queue');
    $ticks=1;
    $metrics['remaining_drain']=measure(static function()use($plugin,&$ticks){
        while(active()>0&&$ticks<130){$plugin->process_message_queue();++$ticks;}
    });
    verify(active()===0&&$ticks<=121,'bounded ticks drain full queue');
    verify(count(logs())===600&&array_count_values(chats())===['101'=>200,'202'=>200,'303'=>200],'all 600 deliveries observed exactly once under controlled success');
    verify((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='terminal' AND payload IS NULL")===200,'all 200 completed rows scrubbed');
    // No active jobs: expired and over-cap terminal summaries must still be pruned.
    $wpdb->query("UPDATE $table SET finished_at=UNIX_TIMESTAMP()-86401 WHERE state='terminal'");
    $plugin->process_message_queue();
    verify((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='terminal'")===100,'idle gate permits bounded age retention without active jobs');
    $plugin->process_message_queue();
    verify((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='terminal'")===0,'subsequent tick finishes old terminal retention');
    for($i=0;$i<1001;++$i){
        $wpdb->insert($table,['event_key'=>hash('sha256','idle-retention-'.$i),'source'=>'test','kind'=>'test',
            'mode'=>'sync','state'=>'terminal','created_at'=>time(),'finished_at'=>time(),'safe_result'=>'fixture']);
    }
    $plugin->process_message_queue();
    verify((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='terminal'")===1000,'idle gate permits cap retention without expired or active jobs');
    verify(store()->needs_worker()===false,'exactly retained cap needs no further maintenance');
    $metrics['ticks']=$ticks;
    $metrics['php']=PHP_VERSION;
    $metrics['db']=$wpdb->get_var('SELECT VERSION()');
    echo 'RESOURCE '.json_encode($metrics,JSON_THROW_ON_ERROR)."\n";

    // Deliberately stale WP option cache in a different process, then schedule repair.
    reset_fixture();
    wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
    start_child('stale','stale-cron');wait_file($dir.'/stale.ready');
    verify(true===wp_schedule_single_event(time()+300,'tgnotify_fixture_unrelated'),'unrelated cron event persisted after stale reader');
    verify(true===C0DX_TGNotify_Queue_Lifecycle::ensure_schedule(store()),'first process repairs schedule');
    // Different wall-clock timestamp ensures a second stale schedule write is observable.
    sleep(2);
    go('stale');$s=join_child('stale')['result'];refresh_options();
    verify($s===true&&C0DX_TGNotify_Queue_Cron::is_scheduled(),'second process recognizes valid recurrence');
    verify(false!==wp_next_scheduled('tgnotify_fixture_unrelated'),'schedule repair preserves unrelated event already persisted');
    $n=0;foreach(_get_cron_array() as $hooks){$n+=count($hooks[C0DX_TGNotify_Queue_Cron::HOOK]??[]);}
    verify($n===1,'one recurring worker after stale-cache repair');
    wp_clear_scheduled_hook('tgnotify_fixture_unrelated');
    wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
    echo "System checks passed: $checks\n";
}finally{
    foreach(array_keys($children) as $name){kill_child($name);}
    // Preserve failure details in CI log, not in the shipped plugin.
    foreach(glob($dir.'/*.err') as $f){if(filesize($f)){fwrite(STDERR,basename($f).': '.substr(file_get_contents($f),0,1000)."\n");}}
    foreach(glob($dir.'/*') as $f){unlink($f);}rmdir($dir);
}
