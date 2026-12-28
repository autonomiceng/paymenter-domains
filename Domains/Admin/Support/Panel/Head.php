<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Plain, Reader, State};
/** A page head: the title with its tag, then one line with the record's own state, a few facts and links. It only
 * renders what it is given: no queries, and a job never takes the head (a job gets its own row). Header actions stay
 * native Filament actions on the page, so their modals, authorisation and refresh hooks are untouched.
 * A page returns heading() from getHeading() and line() from getSubheading(). */
final class Head
{
    private bool $domain = false;
    private bool $demo = false;
    private bool $test = false;
    private bool|string $store = false;
    /** @var ?array{0:string,1:string} */
    private ?array $badge = null;
    private ?State $state = null;
    private ?string $record = null;
    private ?string $help = null;
    /** @var list<list<array{label?:string,fact?:Fact|Plain,url?:string,phone?:bool,title?:?string,named?:array,date?:?string}>> Facts and the link, in the order the page adds them; a group stays on one line. */
    private array $items = [];
    private ?string $note = null;
    private ?string $detail = null;
    private ?array $detailLink = null;
    private function __construct(public readonly string $title, public readonly Reader $reader) {}
    public static function make(string $title, Reader $reader): self { return new self($title, $reader); }
    /** The title is a domain name: it wraps after dots and hyphens. */
    public function domain(): self { $this->domain = true; return $this; }
    /** Demo for seeded records, Test for a registrar test-mode record; $store is the store's Test mode (DemoData::tag). */
    public function tag(bool $demo, bool $test, bool|string $store = false): self { $this->demo = $demo; $this->test = $test; $this->store = $store; return $this; }
    /** What kind of record this is, in the tag's look after the title ("NameSilo, Test"), with a line of help on hover and for screen readers. */
    public function badge(string $words, string $help): self { $this->badge = [$words, $help]; return $this; }
    /** The record's own state. $record names the record, so a skin sweeps the mark only when this record's state changes. $help: what the state's word means, behind a "?". */
    public function state(State $state, string $record, ?string $help = null): self { $this->state = $state; $this->record = $record; $this->help = $help; return $this; }
    /** A fact or a setting's word on the line, after its short label: "Expires Mar 4, 2027". $beside keeps it with the item before it. */
    public function fact(string $label, Fact|Plain $fact, bool $beside = false): self
    { $item = ['label' => $label, 'fact' => $fact]; if ($beside && $this->items) { $this->items[array_key_last($this->items)][] = $item; } else { $this->items[] = [$item]; } return $this; }
    /** A link on the line, such as the registrar account. $phone: only on a phone, where what it opens sits far down the page; there it is a button. $title: its slot's name, when it is one. $beside keeps it with the item before it. */
    public function link(string $label, string $url, bool $phone = false, ?string $title = null, bool $beside = false): self
    { $item = ['label' => $label, 'url' => $url, 'phone' => $phone, 'title' => $title]; if ($beside && $this->items) { $this->items[array_key_last($this->items)][] = $item; } else { $this->items[] = [$item]; } return $this; }
    /** Names the last fact or link as the customer page does (DomainSheet::SLOTS), with its state and its calendar date. */
    public function named(string $key, ?string $state = null, ?string $date = null): self
    { $group = array_key_last($this->items); $item = array_key_last($this->items[$group]); $this->items[$group][$item] += ['named' => ['data-domains-key' => $key, 'data-domains-state' => $state], 'date' => $date]; return $this; }
    /** One sentence that holds for the whole page, last on the line. */
    public function note(string $sentence): self
    {
        $sentence = trim($sentence);
        if ($sentence === '' || !str_ends_with($sentence, '.')) { throw new \InvalidArgumentException('A head note is one sentence.'); }
        $this->note = $sentence;
        return $this;
    }
    /** Sentences on their own line under the state, such as where and when the state was read. Or a few words that end in a link: "Renewal under review" with "Open request #120". */
    public function detail(string $sentences, ?string $link = null, ?string $url = null): self
    {
        $sentences = trim($sentences);
        if ($sentences === '' || ($url === null) !== str_ends_with($sentences, '.')) { throw new \InvalidArgumentException('A head detail ends with a full stop or with its link.'); }
        $this->detail = $sentences; $this->detailLink = $url === null ? null : ['label' => $link, 'url' => $url];
        return $this;
    }
    public function heading(): Htmlable
    { return new HtmlString(view('domains::components.panel.head-title', ['title' => $this->title, 'domain' => $this->domain, 'demo' => $this->demo, 'test' => $this->test, 'store' => $this->store, 'badge' => $this->badge])->render()); }
    /** Null when there is nothing to say under the title. */
    public function line(): ?Htmlable
    {
        if ($this->state === null && $this->items === [] && $this->note === null && $this->detail === null) { return null; }
        return new HtmlString(view('domains::components.panel.head-line', ['tone' => $this->state?->tone($this->reader), 'word' => $this->state?->label(),
            'record' => $this->record, 'help' => $this->help === null ? null : \Paymenter\Extensions\Servers\Domains\Admin\Support\HelpHint::make($this->help, 'About '.$this->state?->label())->toHtml(), 'items' => $this->items, 'note' => $this->note, 'detail' => $this->detail, 'detailLink' => $this->detailLink])->render());
    }
}
