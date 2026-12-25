<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Installation\Runtime;
/** Hook diagnostics. No operation or financial state is written. */
final class HookDiagnostics
{
    private static array $deferred=[];
    public static function context(array $missing): array
    {
        $context=['missing_events'=>array_map(static fn(string $name):string=>match($name){
            'Service saving model event'=>'eloquent.saving: '.\App\Models\Service::class,
            'Service updating model event'=>'eloquent.updating: '.\App\Models\Service::class,
            'Service updated model event'=>'eloquent.updated: '.\App\Models\Service::class,
            default=>$name,
        },$missing),'mode'=>app()->runningInConsole()?'console':'http','pid'=>getmypid()];
        if(app()->runningInConsole()){
            $command=self::command();
            $context['command']=is_string($command)&&preg_match('/^[a-z][a-z0-9:_-]{0,127}$/iD',$command)?$command:null;
        }else{
            // Route templates exclude customer identifiers. Unmatched paths are never logged.
            try{$context['request_path']='/'.ltrim(app('router')->getRoutes()->match(request())->uri(),'/');}
            catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface){$context['request_path']='[unmatched]';}
        }
        $release=config('app.release')??env('RELEASE_ID');
        if(is_string($release)&&preg_match('/^[a-z0-9._:+-]{1,128}$/iD',$release)){$context['release']=$release;}
        return $context;
    }
    /** Shared five-minute window: new HTTP and console processes cannot flood the log. */
    public static function unavailable(string $feature,string $notice,array $missing): void
    {
        $context=self::context($missing);$scope=$context;unset($scope['pid']);
        $key='domains:hook-warning:'.hash('sha256',json_encode([$feature,$notice,$scope],JSON_THROW_ON_ERROR));
        try{if(!\Illuminate\Support\Facades\Cache::add($key,true,300)){return;}}
        catch(\Throwable){ /* A broken cache must not suppress the hook diagnostic. */ }
        logger()->warning('Domains hook unavailable.',['feature'=>$feature,'notice'=>$notice,...$context]);
    }
    /** The artisan command, only when it is the first argument: anything before it may be an option's value. */
    private static function command(): ?string
    { $first=$_SERVER['argv'][1]??null; return is_string($first)&&!str_starts_with($first,'-')?$first:null; }
    public static function deferred(int $operation,array $missing): void
    {
        if(isset(self::$deferred[$operation])){return;}
        self::$deferred[$operation]=true;
        logger()->warning('Domains paid operation deferred: required Service listeners missing.',[
            'operation_id'=>$operation,...self::context($missing)]);
    }
}
