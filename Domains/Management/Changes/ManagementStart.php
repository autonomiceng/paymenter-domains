<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Illuminate\Support\Facades\{DB,Log};
use Paymenter\Extensions\Servers\Domains\Contracts\ManagementProtocol;
use Paymenter\Extensions\Servers\Domains\Jobs\RunOperation;
use Paymenter\Extensions\Servers\Domains\Models\Operation;
/** No daemon required: finish the response first, then enter the same durable engine. What is left goes on as a job, and cron recovers interruptions. */
final class ManagementStart
{
    public static function afterResponse(Operation $op, DomainManagement $engine, ManagementProtocol $driver): void
    {
        DB::afterCommit(static function()use($op,$engine,$driver):void {
            app()->terminating(static function()use($op,$engine,$driver):void {
                try {
                    $engine->run((int)$op->id,$driver,$driver->afterResponseOrigin(),75);
                    if(($wait=RunOperation::wait((int)$op->id))!==null){RunOperation::dispatch((int)$op->id)->delay($wait);}
                }
                catch (\Throwable $error) { Log::warning('Domains immediate management start deferred.',['operation_id'=>$op->id,'exception_class'=>$error::class]); }
            });
        });
    }
}
