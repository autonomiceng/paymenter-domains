<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\Domains\Models\DnsTemplate;
use Paymenter\Extensions\Servers\Domains\Management\Records\{DnsTemplateWrites, SiteDnsDefault};
use Paymenter\Extensions\Servers\Domains\Staff\Access\Staff;
/** The nameservers new domains with hosting get, chosen in Domains > Settings from the nameserver templates.
 * Hosting-plan DNS zones are served by the hosting control panel (Plesk), provisioned by the hosting server
 * extension and never seen by this extension. Nameserver templates only name those nameservers.
 * Registrar DNS (Enom DNS, NameSilo DNSOwl) is used only while a domain points at the registrar's nameservers
 * and stops when the domain transfers out. */
final class DefaultNameservers
{
    /** Names reserved for documentation and testing never resolve on the internet (RFC 2606, RFC 6761). */
    private const RESERVED=['test','example','invalid','localhost','example.com','example.net','example.org'];
    /** Templates the default can use: on, readable and accepted by every connected registrar, so Save never refuses one.
     * @return array<int,array{name:string,hosts:list<string>}> */
    public static function options(): array
    {
        $out=[];
        foreach(DnsTemplate::where('enabled',true)->orderBy('name')->get() as $p){
            if(!$p->enabled || !$p->readProfile() || !SiteDnsDefault::fits($p->nameservers)){continue;}
            $out[(int)$p->id]=['name'=>$p->name,'hosts'=>$p->nameservers];
        }
        return $out;
    }
    /** True when any nameserver is under a reserved test name. */
    public static function testNames(array $nameservers): bool
    {
        foreach($nameservers as $host){
            $host=strtolower(rtrim((string)$host,'.'));
            foreach(self::RESERVED as $name){if($host===$name || str_ends_with($host,'.'.$name)){return true;}}
        }
        return false;
    }
    /** "ns1.example.com and 3 more". */
    public static function summary(array $nameservers): string
    { return reset($nameservers).(count($nameservers)>1?' and '.(count($nameservers)-1).' more':''); }
    /** Use another template. */
    public static function choose(): Action
    {
        return Sheet::edit(Action::make('siteDefault'),'Default nameservers')->modalHeading('Edit default nameservers')
            ->modalDescription('Existing domains keep their nameservers and DNS records.')
            ->modalSubmitActionLabel('Save')
            ->schema(function():array {
                $options=self::options();
                $help=match(true){
                    // One nameserver per line. The helper is drawn inside a span, which can't hold the panel's own list.
                    $options!==[]=>static function(Select $component)use($options):?\Illuminate\Support\HtmlString {
                        $hosts=$options[$component->getState()]['hosts']??[];
                        return $hosts===[]?null:new \Illuminate\Support\HtmlString(implode('<br>',array_map('e',[...$hosts,...(self::testNames($hosts)?['(test names, not for real domains)']:[])])));
                    },
                    !Staff::can(DnsTemplateWrites::MANAGE)=>'Ask staff who manage nameserver templates to add or enable a compatible template.',
                    !DnsTemplate::query()->exists()=>new \Illuminate\Support\HtmlString('Add a template in '.\Paymenter\Extensions\Servers\Domains\Staff\Holdings\DomainNotices::requestLink(\Paymenter\Extensions\Servers\Domains\Admin\Resources\RoutingProfileResource::getUrl('index'),'Nameserver templates').' first.'),
                    default=>'Enable a nameserver template with at least two nameservers or edit one to meet the registrar requirements.',
                };
                return [Select::make('profile')->label('Nameserver template')->required()
                    ->default(fn()=>SiteDnsDefault::profile()?->id)->options(array_map(fn($option)=>$option['name'],$options))->live()->helperText($help)];
            })
            ->visible(fn()=>Staff::canEditDefaultDns())->action(function(array $data,Action $action):void {
                abort_unless(Staff::canEditDefaultDns(),403);
                try{SiteDnsDefault::save(Auth::user(),(int)$data['profile']);}
                catch(\DomainException $e){Notification::make()->warning()->title($e->getMessage())->send();$action->halt();return;}
                Notification::make()->success()->title('Saved')->send();
            });
    }
}
