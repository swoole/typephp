<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/inputs.php';
use TypePhp\Build\EmbeddedOpcodeGenerator;
$root=dirname(__DIR__, 2);
$helper=$argv[1]??'';
if(!is_file($helper)){fwrite(STDERR,"Usage: php measure-cpu4.php <matching-opcode-compiler> <fresh-work-directory> [manifest.json]\n");exit(2);}
$work=$argv[2]??(sys_get_temp_dir().'/typephp-opcode-cpu4-'.bin2hex(random_bytes(8)));
if(!is_readable('/sys/fs/cgroup/cpu.max')||trim(file_get_contents('/sys/fs/cgroup/cpu.max'))!=='400000 100000')throw new RuntimeException('Incorrect CPU quota');
function makeGenerator(string $directory,string $helper,int $jobs):EmbeddedOpcodeGenerator {
 return new EmbeddedOpcodeGenerator($directory,'cpu4-probe',PHP_BINARY,[],PHP_VERSION,'cpu4-worker-benchmark',false,static fn():string=>$helper,$jobs);
}
function statCounters():array {
 $r=[];foreach(file('/sys/fs/cgroup/cpu.stat',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line){[$key,$value]=explode(' ',$line,2);$r[$key]=(int)$value;}return$r;
}
function usageMicros(array $r):int{return($r['ru_utime.tv_sec']+$r['ru_stime.tv_sec'])*1000000+$r['ru_utime.tv_usec']+$r['ru_stime.tv_usec'];}
function measure(EmbeddedOpcodeGenerator $g,TypePhp\Build\EmbeddedOpcodeBatch $batch):array {
 $skips=[];$before=statCounters();$own=usageMicros(getrusage());$child=usageMicros(getrusage(1));$start=hrtime(true);
 $blobs=$g->compile($batch,static function(string $file)use(&$skips):void{$skips[]=$file;});
 $wall=(hrtime(true)-$start)/1e6;$cpu=(usageMicros(getrusage())-$own+usageMicros(getrusage(1))-$child)/1000;
 $after=statCounters();$delta=[];foreach($after as$k=>$v)$delta[$k]=$v-($before[$k]??0);
 $success=array_keys($blobs);sort($success);sort($skips);
 return['wall_ms'=>$wall,'cpu_ms'=>$cpu,'average_cpu_cores'=>$cpu/$wall,'compiled'=>count($success),'skipped'=>count($skips),'success_sha256'=>hash('sha256',json_encode($success)),'skip_sha256'=>hash('sha256',json_encode($skips)),'cpu_stat_delta'=>$delta];
}
// Prove --job 4 launches four PHP VMs, each surviving two isolated requests.
$probe=$work.'/pid-probe';mkdir($probe.'/vendor/package',0777,true);file_put_contents($probe.'/vendor/autoload.php','<?php');
$files=[];for($i=0;$i<8;++$i){$f=$probe.'/vendor/package/'.$i.'.php';file_put_contents($f,'<?php function duplicateCpu4Function():int{return 1;} class DuplicateCpu4Class {}');$files[]=$f;}
$g=makeGenerator($probe.'/build',$helper,4);$batch=$g->prepare($files,[]);$driver=$probe.'/build/cache/opcache/compile-embedded-opcodes.php';
$s=file_get_contents($driver);$s=str_replace('foreach ($argv as $index => $path) {','file_put_contents('.var_export($probe.'/pids',true).',getmypid().PHP_EOL,FILE_APPEND|LOCK_EX); usleep(50000); foreach ($argv as $index => $path) {',$s);file_put_contents($driver,$s);
$blobs=$g->compile($batch);$pids=array_count_values(file($probe.'/pids',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
if(count($blobs)!==8||count($pids)!==4||array_values($pids)!==[2,2,2,2])throw new RuntimeException('Four-worker reuse probe failed');
$report=['environment'=>['php'=>PHP_VERSION,'debug'=>(bool)PHP_DEBUG,'zts'=>(bool)PHP_ZTS,'cpu_quota'=>4,'cpu_max'=>trim(file_get_contents('/sys/fs/cgroup/cpu.max')),'memory_max'=>trim(file_get_contents('/sys/fs/cgroup/memory.max')),'memory_swap_max'=>trim(file_get_contents('/sys/fs/cgroup/memory.swap.max')),'helper'=>$helper,'helper_sha256'=>hash_file('sha256',$helper),'source_sha256'=>hash_file('sha256',$root.'/native/embedded_opcode_compiler.cc'),'shared_host'=>true,'filesystem_page_cache_flushed'=>false],
 'worker_probe'=>['workers'=>count($pids),'requests_per_worker'=>array_values($pids),'compiled'=>count($blobs)],'rounds'=>7,'discard_round_zero'=>true,'cases'=>[]];
$sample=opcodeBenchmarkFiles($root,$argv[3]??null);
file_put_contents($work.'/sample-files.json',json_encode($sample,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
$all=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/vendor',FilesystemIterator::SKIP_DOTS));foreach($it as$f)if($f->isFile()&&$f->getExtension()==='php')$all[]=$f->getPathname();sort($all);
foreach(['sample384'=>$sample,'full_vendor'=>$all]as$name=>$files){
 $expected=null;
 for($round=0;$round<7;++$round){
  $order=$round%2?[4,1]:[1,4];
  foreach($order as$jobs){
   $dir=$work.'/'.$name.'-r'.$round.'-j'.$jobs;
   $g=makeGenerator($dir,$helper,$jobs);$batch=$g->prepare($files,[]);
   $r=measure($g,$batch);$r['round']=$round;$r['jobs']=$jobs;$r['files']=count($files);
   $key=[$r['success_sha256'],$r['skip_sha256']];if($expected===null)$expected=$key;else if($expected!==$key)throw new RuntimeException('Different results across worker counts');
   $warm=makeGenerator($dir,$helper,4);(new ReflectionProperty($warm,'nativeCompiler'))->setValue($warm,static fn():string=>throw new RuntimeException('Warm cache started worker'));
   $start=hrtime(true);$warmBatch=$warm->prepare($files,[]);if($warmBatch->pendingCount()!==0||count($warm->compile($warmBatch))!==$r['compiled'])throw new RuntimeException('Warm misses');
   $r['warm_ms']=(hrtime(true)-$start)/1e6;$r['warm_misses']=$warmBatch->pendingCount();
   $report['cases'][$name][]=$r;
   file_put_contents($work.'/measurements.json',json_encode($report,JSON_PRETTY_PRINT)."\n");
   echo $name,' r',$round,' --job ',$jobs,' ',round($r['wall_ms'],3),'ms CPU=',round($r['cpu_ms'],3),'ms throttle=',($r['cpu_stat_delta']['throttled_usec']??0),'us',"\n";
  }
 }
}
