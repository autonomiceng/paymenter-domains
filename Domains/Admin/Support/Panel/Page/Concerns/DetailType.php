<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\Concerns;
use Filament\Schemas\Schema;
use Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Page\{RecordDetailPage, Section};
use Paymenter\Extensions\Servers\Domains\Admin\Support\Sheet;
/** A record page: the head, then the sheet of sections, with the rail beside it (under it on a phone). */
trait DetailType
{
    use RendersType;
    /** The sheet, top to bottom. @return list<Section> */
    abstract protected function sections(): array;
    /** Beside the sheet: activity, or a few facts about the account. @return list<Section> */
    protected function rail(): array { return []; }
    /** Section titles in sheet order. A state adds sections, notices and rows but never re-sorts them; unlisted ones lead. @return list<string> */
    protected function sectionOrder(): array { return []; }
    /** Independent issues spanning sections, one notice each under the head. @var list<\Paymenter\Extensions\Servers\Domains\Admin\Support\Panel\Row> */
    protected array $pageNotices = [];
    final public function content(Schema $schema): Schema
    {
        $record = $this instanceof RecordDetailPage;
        $sections = self::sectionsOnly($this->sections(), 'The sheet'); $order = array_flip($this->sectionOrder());
        usort($sections, static fn (Section $a, Section $b): int => ($order[$a->title] ?? -1) <=> ($order[$b->title] ?? -1));
        $railSections = self::sectionsOnly($this->rail(), 'The rail');
        foreach ([...$sections, ...$railSections] as $section) {
            if ($section->hasPartial() && !$record) { throw new \InvalidArgumentException('A partial view belongs on a record Detail page.'); }
        }
        $sheet = array_map(static fn (Section $s) => $s->toSchema(), $sections);
        $split = $railSections ? Sheet::split($sheet, array_map(static fn (Section $s) => $s->toSchema(), $railSections), 'sheet') : Sheet::single($sheet, 'sheet');
        $notice = !$this->pageNotices ? [] : [\Filament\Schemas\Components\Group::make($this->pageNotices)->columnSpanFull()->extraAttributes(['class' => 'domains-page-notice', 'data-piece' => 'page-notice', 'role' => 'status'])];
        return $schema->components([...$notice, $split]);
    }
}
