<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel;
use Illuminate\Contracts\Support\Htmlable;
use Paymenter\Extensions\Servers\Domains\Presentation\{Fact, Plain, Reader, State, Tone};
use Paymenter\Extensions\Servers\Domains\Presentation\Codes\Coded;
/** One value on a panel: a State with its mark, a Plain word, or a Fact, then an optional sentence under it. Nothing
 * else: no bare text, colour, icon or class. A State's tone comes from its reader; staff may get one more line with
 * times and codes, which customers never see. Renders the domains::components.panel.value Blade component, which
 * emits neutral domains-panel-* classes and data-domains-tone, and reads as stacked text in plain Filament. */
final class Value implements Htmlable
{
    /** @param list<Fact> $extra Staff only. */
    private function __construct(public readonly string $kind, public readonly string $word, public readonly ?Tone $tone, public readonly ?Fact $fact,
        public readonly ?string $sub, public readonly ?Reader $reader, public readonly ?string $record, public readonly array $extra = [], public readonly ?State $state = null, public readonly ?Fact $subAt = null, public readonly ?\Illuminate\Support\HtmlString $tag = null, public readonly bool $labelled = false, public readonly ?string $note = null, public readonly ?string $url = null)
    { assert($sub === null || trim($sub) !== '' && !Fact::isWord($sub), 'A line under a value is a sentence, never a state or plain word: '.$sub); }

    /** $record names the record the state belongs to, so a skin sweeps the mark only on a real change. */
    /** $at ends the reason with its time, as a retry reads: "Release the hold. Next try, <time>." */
    public static function state(State $state, Reader $reader, ?string $reason = null, ?string $record = null, ?Fact $at = null): self
    {
        if ($at !== null && $reason === null) { throw new \InvalidArgumentException('A time ends a sentence.'); }
        return new self('state', $state->label(), $state->tone($reader), null, $reason, $reader, $record, [], $state, $at);
    }
    /** A state over a sentence that ends in a short label and its time, read like a fact's: "Couldn't read" over
     * "The check got no clear answer. Last tried <time>", beside answer rows that read the same. */
    public static function stateAt(State $state, Reader $reader, string $label, Fact $at): self
    { return new self('state', $state->label(), $state->tone($reader), null, $label, $reader, null, [], $state, $at, null, true); }
    /** A provider code's state. An unmapped code keeps the code on the staff line. */
    public static function coded(Coded $coded, Reader $reader, ?string $reason = null, ?string $record = null): self
    { $value = self::state($coded->state, $reader, $reason, $record); return $coded->code === null ? $value : $value->detail($coded->code); }
    /** $at follows a short label with no punctuation, as under a fact: "Last confirmed <time>". */
    public static function plain(Plain $plain, ?string $sub = null, ?Fact $at = null): self
    {
        if ($at !== null && $sub === null) { throw new \InvalidArgumentException('A time follows a label.'); }
        return new self('plain', $plain->label(), null, null, $sub, null, null, [], null, $at);
    }
    /** $at follows a short label under the fact, with no punctuation, as the mock's schedule reads: "Weekly, Sunday 03:00"
     * over "Next <time>". */
    public static function fact(Fact $fact, ?string $sub = null, ?Fact $at = null): self
    {
        if ($at !== null && $sub === null) { throw new \InvalidArgumentException('A time follows a label.'); }
        return new self('fact', $fact->text, null, $fact, $sub, null, null, [], null, $at);
    }
    /** The staff line's next automatic step: "Next request check <time>", or that it is due now. */
    public function next(int $at, string $label): self { return $this->detail(Fact::next($at, $label)); }
    /** A staff time. Each labelled time gets its own line. */
    public function when(int|\DateTimeInterface $at, ?string $label = null): self { return $this->detail(Fact::date($at, Reader::Staff, $label)); }
    /** Codes, provider names or times for staff, on the line under the reason. */
    public function detail(Fact ...$facts): self
    {
        if ($this->reader === null) { throw new \LogicException('Only a state has a staff line.'); }
        return new self($this->kind, $this->word, $this->tone, $this->fact, $this->sub, $this->reader, $this->record, [...$this->extra, ...array_values($facts)], $this->state, $this->subAt, $this->tag, $this->labelled, $this->note);
    }
    /** One sentence for staff at the end of the line under the reason, after its times: what they mean or what to do
     * before them, so the reason above stays a reason. */
    public function note(string $sentence): self
    {
        $sentence = trim($sentence);
        if ($this->reader === null) { throw new \LogicException('Only a state has a staff line.'); }
        if ($sentence === '' || !str_ends_with($sentence, '.')) { throw new \InvalidArgumentException('The staff line ends with a sentence.'); }
        return new self($this->kind, $this->word, $this->tone, $this->fact, $this->sub, $this->reader, $this->record, $this->extra, $this->state, $this->subAt, $this->tag, $this->labelled, $sentence);
    }
    /** The staff line's closing sentence, empty for customers. */
    public function shownNote(): ?string { return $this->reader === Reader::Staff ? $this->note : null; }
    /** A staff warning whose sentence already says what needs attention. */
    public static function warning(string $sentence, ?string $sub = null): self
    { return new self('state', $sentence, State::NeedsReview->tone(Reader::Staff), null, $sub, Reader::Staff, null, state: State::NeedsReview); }
    /** The state's word without its mark, for a row whose cause the page's one notice already gives. */
    public function quiet(): self { return new self('plain', $this->word, null, null, $this->sub, null, null); }
    /** True for Checking: we wait on the registrar, so a row holding it gets the waiting edge. */
    public function waits(): bool { return $this->state === State::Checking; }
    /** The staff line, empty for customers. @return list<Fact> */
    public function shownExtra(): array { return $this->reader === Reader::Staff ? $this->extra : []; }
    /** The Demo tag that belongs after the first line, beside the name it marks. */
    public function tagged(?\Illuminate\Support\HtmlString $tag): self
    { return $tag === null ? $this : new self($this->kind, $this->word, $this->tone, $this->fact, $this->sub, $this->reader, $this->record, $this->extra, $this->state, $this->subAt, $tag, $this->labelled, $this->note); }
    /** The same value as a link to the list it counts. Say it last: the other builders start a value without it. */
    public function linked(?string $url): self
    { return $url === null ? $this : new self($this->kind, $this->word, $this->tone, $this->fact, $this->sub, $this->reader, $this->record, $this->extra, $this->state, $this->subAt, $this->tag, $this->labelled, $this->note, $url); }
    /** The first line only, for a list cell whose reason repeats on every row and is on the record's page. */
    public function line(): self
    { return new self($this->kind, $this->word, $this->tone, $this->fact, null, $this->reader, $this->record, [], $this->state, null, $this->tag); }
    public function toHtml(): string { return view('domains::components.panel.value', ['value' => $this])->render(); }
}
