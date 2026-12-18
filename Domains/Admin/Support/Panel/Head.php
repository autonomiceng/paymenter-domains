<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Reader, State};
/** A page head: the title with its tag, then one line with the record's own state, a few facts and one link. It only
 * renders what it is given: no queries, and a job never takes the head (a job gets its own row). Header actions stay
 * native Filament actions on the page, so their modals, authorisation and refresh hooks are untouched.
 * A page returns heading() from getHeading() and line() from getSubheading(). */
final class Head
{
    private bool $domain = false;
    private bool $demo = false;
    private bool $test = false;
    private bool|string $store = false;
    private ?State $state = null;
    private ?string $record = null;
    /** @var list<array{label:string,fact:Fact}> */
    private array $facts = [];
    private ?array $link = null;
    private ?string $note = null;
    private ?string $detail = null;
    private function __construct(public readonly string $title, public readonly Reader $reader) {}
    public static function make(string $title, Reader $reader): self { return new self($title, $reader); }
    /** The title is a domain name: it wraps after dots and hyphens. */
    public function domain(): self { $this->domain = true; return $this; }
    /** Demo for seeded records, Test for a registrar test-mode record; $store is the store's Test mode (DemoData::tag). */
    public function tag(bool $demo, bool $test, bool|string $store = false): self { $this->demo = $demo; $this->test = $test; $this->store = $store; return $this; }
    /** The record's own state. $record names the record, so a skin sweeps the mark only when this record's state changes. */
    public function state(State $state, string $record): self { $this->state = $state; $this->record = $record; return $this; }
    /** A fact on the line, after its short label: "Expires Mar 4, 2027". */
    public function fact(string $label, Fact $fact): self { $this->facts[] = ['label' => $label, 'fact' => $fact]; return $this; }
    /** The one link on the line, such as the registrar account. */
    public function link(string $label, string $url): self { $this->link = ['label' => $label, 'url' => $url]; return $this; }
    /** One sentence that holds for the whole page, last on the line. */
    public function note(string $sentence): self
    {
        $sentence = trim($sentence);
        if ($sentence === '' || !str_ends_with($sentence, '.')) { throw new \InvalidArgumentException('A head note is one sentence.'); }
        $this->note = $sentence;
        return $this;
    }
    /** Sentences on their own line under the state, such as where and when the state was read. */
    public function detail(string $sentences): self
    {
        $sentences = trim($sentences);
        if ($sentences === '' || !str_ends_with($sentences, '.')) { throw new \InvalidArgumentException('A head detail ends with a full stop.'); }
        $this->detail = $sentences;
        return $this;
    }
    public function heading(): Htmlable
    { return new HtmlString(view('domains::components.panel.head-title', ['title' => $this->title, 'domain' => $this->domain, 'demo' => $this->demo, 'test' => $this->test, 'store' => $this->store])->render()); }
    /** Null when there is nothing to say under the title. */
    public function line(): ?Htmlable
    {
        if ($this->state === null && $this->facts === [] && $this->link === null && $this->note === null && $this->detail === null) { return null; }
        return new HtmlString(view('domains::components.panel.head-line', ['tone' => $this->state?->tone($this->reader), 'word' => $this->state?->label(),
            'record' => $this->record, 'facts' => $this->facts, 'link' => $this->link, 'note' => $this->note, 'detail' => $this->detail])->render());
    }
}
