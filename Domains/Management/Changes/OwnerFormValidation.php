<?php
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Management\Changes;
use Paymenter\Extensions\Servers\Domains\Management\Contacts\{ContactDetails, ContactValidation, PhoneNumber};
use Paymenter\Extensions\Servers\Domains\Registrars\Dispatch\RegistrarRegistry;
/** Safe field identifiers and reason codes only; never carry submitted values or provider errors. */
final class OwnerFormValidation extends \DomainException
{
    public function __construct(public readonly array $fields, private readonly array $nameservers=[], private readonly array $refusals=[]) { parent::__construct('Invalid domain form.'); }
    /** The owner form's field names for a contact refusal, with its phone refusal text. */
    public static function contact(ContactValidation $error): self
    {
        $field=static fn(string $path)=>preg_replace('/^contacts\\.[^.]+\\./','contact.',$path);
        return new self(array_values(array_unique(array_map($field,$error->fields))),refusals:array_combine(array_map($field,array_keys($error->refusals)),$error->refusals));
    }
    public function messages(string $domain, #[\SensitiveParameter] array $input=[], string $registrar='enom'): array
    {
        $out=[];
        foreach ($this->fields as $field) {
            $out[$field==='privacy'?'owner_action':$field]=match($field) {
                'privacy'=>'WHOIS privacy is not offered yet. Reload this page and save again without it.',
                'nameservers'=>OwnerNameservers::message($this->nameservers,$input['nameservers']??null,$domain),
                'ds.key_tag'=>'Enter a number from 0 to 65535.',
                'ds.algorithm','ds.digest_type'=>'Choose an option from the list.',
                'ds.digest'=>'Enter the digest your DNS provider gives you: 64 characters for SHA-256 or 40 for SHA-1.',
                'glue.host'=>'Enter a hostname under '.$domain.', such as ns1.'.$domain.'.',
                'glue.ip'=>RegistrarRegistry::ipv4Glue($registrar)?'Enter one public IPv4 address.':'Enter one public IPv4 or IPv6 address.',
                default=>$this->refusals[$field]??self::fieldMessage($field,$registrar)??'Check this field.',
            };
        }
        return $out;
    }
    private static function fieldMessage(string $field,string $registrar): ?string
    {
        if (str_starts_with($field,'contact.')) {
            $key=substr($field,8);$limit=ContactDetails::limits($registrar)[$key]??255;
            return match($key) {
                'country'=>'Choose a country from the list.',
                'email_address'=>'Enter a valid email address.',
                'phone'=>PhoneNumber::TEN_DIGITS,
                'state_province'=>$registrar==='namesilo'?'For the US or Canada, enter the 2-letter state or province code. For other countries, enter its name.':'Enter your state or province.',
                default=>'Enter '.match($key) {'first_name'=>'your first name','last_name'=>'your last name','address1'=>'your street address','address2'=>'the second address line','city'=>'your city','postal_code'=>'your postal code','organization_name'=>'your organization',default=>'this contact detail'}.'. Use '.$limit.' or fewer characters. Accented and non-Latin letters count as 2 or more.',
            };
        }
        return null;
    }
}
