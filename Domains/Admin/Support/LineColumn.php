<?php
// MIT, Copyright (c) 2026 Autonomic Engineering.
declare(strict_types=1);
namespace Paymenter\Extensions\Servers\Domains\Admin\Support;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Tables\Columns\Column;
/** A table cell with one line for each registrar account, at the same height in every column. Its state is the lines, as text or HTML. */
final class LineColumn extends Column implements HasEmbeddedView
{
    private ?\Closure $marked=null;
    private ?\Closure $phoneKeys=null;
    /** Which line, by its place, stands out in every cell of the row. */
    public function marked(\Closure $line): static {$this->marked=$line;return $this;}
    /** The lines that carry this amount's row heading on a phone. */
    public function phoneKeys(\Closure $keys): static {$this->phoneKeys=$keys;return $this;}
    public function toEmbeddedHtml(): string
    {
        $html='';$label=e($this->getLabel());$marked=$this->marked===null?null:$this->evaluate($this->marked);
        $keys=$this->phoneKeys===null?[]:$this->evaluate($this->phoneKeys);
        foreach(array_values($this->getState()??[]) as $i=>$line){
            $style=$i>0?' style="--nth:'.$i.'"':'';
            if($keys[$i]??false){$html.='<span class="domains-amount-key" aria-hidden="true"'.$style.'>'.$label.'</span>';}
            $html.='<div class="domains-account-line'.($i===$marked?' domains-line-marked':'').'" data-label="'.$label.'"'.$style.'>'.e($line).'</div>';
        }
        return '<div class="domains-account-lines">'.$html.'</div>';
    }
}
