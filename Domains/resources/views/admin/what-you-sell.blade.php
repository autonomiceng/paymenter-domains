<x-filament-panels::page>
    @include('domains::components.panel.page-poll', ['poll' => $this->poll()])
    <style>
        .domains-sell{display:grid;gap:1.5rem}
        .domains-sell-add{display:flex;gap:.75rem;align-items:center;max-width:24rem}.domains-sell-add .fi-input-wrp{flex:1}
        .domains-sell-choices{display:flex;flex-wrap:wrap;gap:.5rem}
        .domains-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
        .domains-sell-table{--sell-edge:20px;--sell-rule:var(--panel-line-soft,var(--gray-200));--sell-quiet:var(--panel-fg-2,var(--gray-500));--sell-strong:var(--panel-fg-1,var(--gray-950));--sell-card:var(--panel-card,Canvas);--sell-loss:var(--danger-600);--sell-best:var(--success-600);--sell-band:color-mix(in srgb,var(--sell-quiet) 10%,transparent)}
        .dark .domains-sell-table{--sell-rule:var(--panel-line-soft,#ffffff14);--sell-quiet:var(--panel-fg-2,var(--gray-400));--sell-strong:var(--panel-fg-1,#fff);--sell-card:var(--panel-card,var(--gray-900));--sell-loss:var(--danger-400);--sell-best:var(--success-400)}
        .domains-sell-table .fi-ta-table :is(td,th){white-space:nowrap;vertical-align:middle}
        .domains-sell-table .fi-ta-table>thead>tr,.dark .domains-sell-table .fi-ta-table>thead>tr{background:none}
        .domains-sell-table .fi-ta-table .fi-ta-header-group-cell{padding:8px 6px 0 10px;border:0;color:var(--sell-quiet);font-size:13px;font-weight:500;line-height:20px;text-align:center}
        .domains-sell-table .fi-ta-table th.fi-ta-header-cell{border:0;padding:4px 6px 8px}
        .domains-sell-table th .domains-help-beside{display:inline-flex;align-items:center;gap:3px;padding:0;vertical-align:middle}
        .domains-sell-table .domains-help-beside>.fi-icon-btn.domains-help{margin-inline:0;width:18px;height:18px}
        {{-- The sort arrow stands before Cost, so the word keeps the right edge of its amounts. --}}
        .domains-sell-table th.fi-align-end .fi-ta-header-cell-sort-btn{flex-direction:row-reverse;justify-content:flex-start}
        {{-- A row is as many lines high as it has registrars, and every cell keeps the same lines. --}}
        .domains-sell-table .fi-ta-table td.fi-ta-cell:has(.domains-account-lines){padding:0!important}.domains-sell-table .domains-account-lines{display:grid;width:100%;padding:4px 0}.domains-sell-table .fi-ta-row:not(:has(.domains-account-line+.domains-account-line)) .domains-account-lines{padding-block:8px}
        .domains-sell-table .domains-account-line{display:flex;align-items:center;height:28px;padding-inline:6px;font-size:14px;line-height:20px;color:var(--sell-quiet);font-variant-numeric:tabular-nums}
        .domains-sell-table .fi-align-end .domains-account-line{justify-content:flex-end}
        .domains-sell-table .fi-ta-table td .fi-ta-text{padding:8px 6px}
        {{-- The registrar that sells the TLD reads as one line, from its name to its last amount. --}}
        .domains-sell-table .domains-line-marked{color:var(--sell-strong)}.domains-sell-table td:not(.domains-sell-more) .domains-line-marked{background:var(--sell-band)}
        .domains-sell-table .domains-sell-price .domains-account-line:not(:has(.domains-amount-limit)){font-weight:600;color:var(--sell-strong)}
        .domains-amount-success{color:var(--sell-best);font-weight:600}.domains-amount-danger{color:var(--sell-loss)}
        {{-- The words take the place of the amounts, across the middle of the group, and widen no column. --}}
        .domains-amount-limit{display:flex;justify-content:center;width:0;margin-inline:auto}
        .domains-sell-state,.domains-sell-table td .domains-help-beside{display:inline-flex;flex:none;align-items:center;gap:4px;padding:0}.domains-sell-table .fi-ta-table .fi-ta-row td.fi-ta-cell :is(.fi-badge,.fi-badge *,.domains-help){flex:none;max-width:none;overflow:visible}
        {{-- An empty status mark, in the same place as the filled one. --}}
        .domains-sell-mark{display:inline-flex;flex:none;align-items:center;gap:7px;height:26px;margin-inline-start:-6px;padding:0 8px 0 6px;border-radius:6px;font-weight:500;color:var(--sell-quiet)}.domains-sell-mark svg{width:14px;height:16px;fill:none;stroke:currentColor;stroke-width:1.4;stroke-linejoin:round}
        .domains-amount-key{display:none}button.domains-sell-mark{color:var(--panel-cyan,var(--primary-600))}
        button.domains-sell-mark:is(:hover,:focus-visible){background:color-mix(in srgb,var(--sell-quiet) 16%,transparent);color:var(--sell-strong)}button.domains-sell-mark:focus-visible{outline:2px solid var(--primary-500)}
        .domains-sell-table .fi-ta-table :is(.domains-sell-register,.domains-sell-renew,.domains-sell-transfer).domains-sell-cost,.domains-sell-table .fi-ta-table .fi-ta-header-group-cell{border-inline-start:1px solid var(--sell-rule)}
        .domains-sell-table .fi-ta-table tr>:first-child{padding-inline-start:var(--sell-edge)}.domains-sell-table .fi-ta-table thead tr>:last-child,.domains-sell-table .fi-ta-row>:last-child .domains-account-line{padding-inline-end:14px}.domains-sell-table thead .fi-ta-selection-cell{text-align:start}.domains-sell-table .fi-ta-table-head-groups-row{border:0}
        {{-- The tick box and the TLD stay in view while a narrow screen scrolls the amounts. --}}
        .domains-sell-table :is(.fi-ta-selection-cell,.domains-sell-pin){position:sticky;left:0;z-index:1;background:var(--sell-card)}
        .domains-sell-table .fi-ta-selection-cell{width:3rem;min-width:3rem}.domains-sell-table .fi-ta-selection-cell+.domains-sell-pin{left:3rem}
        .domains-sell-table .fi-ta-row.fi-selected>:is(.fi-ta-selection-cell,.domains-sell-pin){position:sticky;background:linear-gradient(#8881,#8881),var(--sell-card)}
        @media(min-width:40.01rem) and (max-width:92rem){.domains-sell-table .domains-account-line,.domains-sell-table .fi-ta-table td .fi-ta-text,.domains-sell-table .fi-ta-table th.fi-ta-header-cell{padding-inline:4px}.domains-sell-table{--sell-edge:14px}}
        @media(min-width:40.01rem) and (max-width:85rem){
            .domains-sell-table :is(.domains-account-line,.domains-sell-state .fi-badge){font-size:13px}
            .domains-sell-table .domains-account-line,.domains-sell-table .fi-ta-table td .fi-ta-text,.domains-sell-table .fi-ta-table th.fi-ta-header-cell{padding-inline:3px}
            .domains-sell-table .fi-ta-cell-status .domains-account-line{padding-inline-end:0}.domains-sell-table .fi-ta-table thead tr>:last-child,.domains-sell-table .fi-ta-row>:last-child .domains-account-line{padding-inline-end:6px}
            .domains-sell-table .fi-ta-table .fi-ta-selection-cell{width:2.25rem!important;min-width:2.25rem!important;max-width:none!important;padding-inline:14px 0!important}.domains-sell-table .fi-ta-selection-cell+.domains-sell-pin{left:2.25rem!important}
        }
        @media(max-width:40rem){
            {{-- The account and year choices share a row, and search and the buttons wrap below, so nothing is cut. --}}
            .domains-sell-table .fi-ta-header-toolbar>div:last-child{flex-wrap:wrap;width:100%;row-gap:.75rem}.domains-sell-table .fi-ta-header-toolbar>.fi-ta-actions:not(:has(>:not([style*="display: none"]))){display:none}
            .domains-sell-choices{flex:1 0 100%;flex-wrap:nowrap}.domains-sell-choices .fi-input-wrp{flex:1 1 auto;min-width:0}
            .domains-sell-table .fi-ta-header-toolbar .fi-ta-search-field{flex:1 0 100%;width:auto;max-width:none}
            {{-- One grid for the price, then each registrar's costs and profit. Keep the native sort and selection controls. --}}
            .domains-sell-table :is(.fi-ta-ctn,.fi-ta-content-ctn,.fi-ta-main){overflow:visible}
            .domains-sell-table .fi-ta-table,.domains-sell-table .fi-ta-table>tbody{display:block;width:100%;min-width:0}
            .domains-sell-table .fi-ta-table>thead,.domains-sell-table .fi-ta-row{display:grid;grid-template-columns:24px minmax(0,1.46fr) 1.22fr 1fr 1fr;align-items:center;width:100%;padding:0 12px 3px;border-bottom:1px solid var(--sell-rule)}
            .domains-sell-table .fi-ta-table>thead{position:sticky;top:4rem;z-index:3;background:var(--sell-card);padding-block:8px}
            .domains-sell-table .fi-ta-table>thead>tr{display:contents}
            .domains-sell-table .fi-ta-table>thead :is(th,td){display:none;width:auto;min-width:0;height:auto!important;padding:0!important;border:0!important;font-size:12px}
            .domains-sell-table .fi-ta-table>thead .fi-ta-selection-cell{display:block;grid-area:1/1}
            .domains-sell-table .fi-ta-table>thead .domains-sell-pin{display:block;grid-area:1/2;justify-self:start;position:static;background:none}
            .domains-sell-table .fi-ta-table>thead .fi-ta-header-group-cell{display:block;grid-row:1;text-align:end}
            .domains-sell-table .fi-ta-table>thead .fi-ta-header-cell-register-cost:has(button){display:block;grid-area:1/2;justify-self:start;margin-inline-start:39px}
            .domains-sell-table .fi-ta-table>thead .fi-ta-header-cell-register-cost:is([aria-sort=ascending],[aria-sort=descending]){margin-inline-start:30px}
            .domains-sell-table .fi-ta-table>thead .fi-ta-header-cell-sort-btn{flex-direction:row;justify-content:flex-start;width:auto;min-height:24px;margin:0;padding:0;gap:1px;font-size:12px}
            .domains-sell-table .fi-ta-header-cell-sort-btn svg{width:12px}
            .domains-sell-table .fi-ta-table>thead:not(:has(.fi-ta-header-cell-register-price)) .fi-ta-header-cell-register-profit,.domains-sell-table .fi-ta-table>thead .fi-ta-header-cell-register-price{display:block;grid-area:1/2;justify-self:end;margin-right:-2px}
            .domains-sell-table thead .domains-help-beside{font-size:0;gap:0}
            .domains-sell-table thead .domains-help-beside>.fi-icon-btn.domains-help{min-width:26px;width:26px;min-height:32px;height:32px}
            .domains-sell-table .fi-ta-table :is(td,th).fi-ta-selection-cell{width:24px!important;min-width:0!important;background:none!important}
            .domains-sell-table .fi-ta-row td.domains-sell-pin .fi-ta-col{min-width:0;max-width:100%}
            .domains-sell-table .fi-ta-row .fi-ta-cell-registrar .domains-account-line{white-space:normal;overflow-wrap:anywhere}
            {{-- Let a long status wrap between the mark and Help, within its own columns. --}}
            .domains-sell-table .fi-ta-table .fi-ta-row td.fi-ta-cell-status :is(.domains-help-beside,.domains-sell-state,.fi-badge,.fi-badge *){flex-shrink:1;min-width:0;white-space:normal;text-align:start}
            .domains-sell-table .fi-ta-cell-status .domains-help-beside>.fi-icon-btn.domains-help{min-width:32px;width:32px;margin-inline:0}
            .domains-sell-table .fi-ta-row>td.fi-ta-cell{display:block;width:auto;min-width:0;height:auto!important;padding:0!important;border:0;grid-column:1/-1}
            .domains-sell-table .fi-ta-row>td.fi-ta-cell:has(.domains-account-lines),.domains-sell-table .fi-ta-row .fi-ta-col:has(.domains-account-lines),.domains-sell-table .domains-account-lines{display:contents}
            .domains-sell-table .fi-ta-row>td.fi-ta-selection-cell{grid-area:1/1;position:static;padding:0!important}
            .domains-sell-table .fi-ta-row>td.domains-sell-pin{grid-area:1/2;position:static;background:none!important}
            .domains-sell-table .fi-ta-row .fi-ta-text{padding:0!important;min-height:32px;display:flex;align-items:center;font-size:13px;white-space:normal;overflow-wrap:anywhere}
            .domains-sell-table :is(.domains-account-line,.domains-amount-key){height:21px;grid-row:calc(3 + 10*var(--nth,0));min-width:0;padding-inline:0!important;font-size:13px}
            .domains-sell-table .domains-account-line:empty{display:none}
            .domains-sell-table .domains-sell-price .domains-account-line{grid-row:3;font-weight:600;color:var(--sell-strong)}
            .domains-sell-table .fi-ta-cell-registrar .domains-account-line{grid-column:1/3;font-weight:500;min-height:30px;height:auto}
            .domains-sell-table .fi-ta-cell-status .domains-account-line{grid-column:3/-1;min-height:30px;height:auto}
            .domains-sell-table .fi-ta-cell-status .domains-account-line:has(button.domains-sell-mark){min-height:38px}
            {{-- The first line names the TLD, registrar and sale state. Its price, cost and profit share a band. --}}
            .domains-sell-table .fi-ta-cell-registrar .domains-account-line:first-child{grid-area:1/3;justify-content:center}
            .domains-sell-table .fi-ta-cell-status .domains-account-line:first-child{grid-area:1/4/2/-1;justify-content:end}
            .domains-sell-table .fi-ta-row:has(.domains-sell-price .domains-account-line:not(:empty))::after{content:"Price";grid-area:3/1/4/3;padding-left:8px;font-size:13px;font-weight:600}
            .domains-sell-table td:not(.domains-sell-more) .domains-line-marked{background:none}
            .domains-sell-table .fi-ta-row:has(.domains-line-marked)::before{content:"";grid-area:1/1/6/-1;align-self:stretch;background:var(--sell-band);margin-inline:-12px;pointer-events:none}
            .domains-sell-table .domains-amount-key{display:block;grid-column:1/3;color:var(--sell-quiet);padding-left:8px!important}
            .domains-sell-table .domains-sell-cost :is(.domains-account-line,.domains-amount-key){grid-row:calc(4 + 10*var(--nth,0))}
            .domains-sell-table .domains-sell-profit :is(.domains-account-line,.domains-amount-key){grid-row:calc(5 + 10*var(--nth,0))}
            .domains-sell-table :is(.domains-sell-register .domains-account-line,.fi-ta-header-group-cell.domains-sell-register){grid-column:3}
            .domains-sell-table :is(.domains-sell-renew .domains-account-line,.fi-ta-header-group-cell.domains-sell-renew){grid-column:4}
            .domains-sell-table :is(.domains-sell-transfer .domains-account-line,.fi-ta-header-group-cell.domains-sell-transfer){grid-column:5}
            .domains-sell-table .fi-ta-row .domains-account-line:has(>.domains-amount-limit){grid-row:calc(4 + 10*var(--nth,0))/span 2;align-self:start;height:auto;font-weight:400;color:var(--sell-quiet)}
            .domains-sell-table .domains-amount-limit{display:block;width:auto;margin:0;padding-inline-start:8px;white-space:normal;text-align:end;font-size:12px;line-height:18px}
            {{-- A column staff turned on follows its registrar's amounts, named and on its own row. --}}
            .domains-sell-table .domains-sell-more .domains-account-line{grid-column:1/-1;justify-content:space-between;gap:12px;font-size:13px}.domains-sell-table .domains-sell-more .domains-account-line::before{content:attr(data-label)}
            .domains-sell-table .fi-ta-cell-account-name .domains-account-line{grid-row:calc(6 + 10*var(--nth,0))}.domains-sell-table .fi-ta-cell-holders .domains-account-line{grid-row:calc(7 + 10*var(--nth,0))}.domains-sell-table .fi-ta-cell-terms .domains-account-line{grid-row:calc(8 + 10*var(--nth,0))}.domains-sell-table .fi-ta-cell-three-years .domains-account-line{grid-row:calc(9 + 10*var(--nth,0))}.domains-sell-table .fi-ta-cell-restore-cost .domains-account-line{grid-row:calc(10 + 10*var(--nth,0))}.domains-sell-table .fi-ta-cell-privacy .domains-account-line{grid-row:calc(11 + 10*var(--nth,0))}
            .domains-sell-table .fi-ta-cell-pricing .domains-account-line{grid-row:200}
            .domains-sell-table .fi-ta-row>td.fi-ta-cell-renewal{display:flex;align-items:center;justify-content:space-between;gap:12px;grid-row:200;font-size:13px}.domains-sell-table .fi-ta-cell-renewal::before{content:attr(data-label);color:var(--sell-quiet)}.domains-sell-table .fi-ta-cell-renewal .fi-ta-col{width:auto}
            .domains-sell-mark{position:relative;height:22px}button.domains-sell-mark::after{content:"";position:absolute;inset:-8px 0}
        }
        @media(max-width:22.49rem){
            .domains-sell-table .fi-ta-row>td.domains-sell-pin{grid-column:2/-1}
            .domains-sell-table .fi-ta-cell-registrar .domains-account-line:first-child{grid-area:2/1/3/3;justify-content:start}
            .domains-sell-table .fi-ta-cell-status .domains-account-line:first-child{grid-area:2/3/3/-1;justify-content:start}
        }
        .domains-move{--move-rule:var(--gray-200);--move-quiet:var(--gray-600);display:grid;gap:10px;font-size:14px;line-height:20px;color:var(--gray-950)}.dark .domains-move{--move-rule:#ffffff1f;--move-quiet:var(--panel-fg-2,var(--gray-400));color:#fff}
        .fi-btn-group.domains-move-choice{width:100%;padding:3px;border:1px solid var(--gray-300);box-shadow:none}.dark .fi-btn-group.domains-move-choice{border-color:#ffffff33}
        .domains-move-choice input+.fi-btn.fi-color.fi-btn-group-btn{border-color:transparent;border-radius:6px;background:none;color:inherit;box-shadow:none}.domains-move-choice input:checked+.fi-btn.fi-color.fi-btn-group-btn{background:color-mix(in srgb,var(--primary-500) 30%,transparent)}.domains-move-choice input:focus-visible+.fi-btn.fi-color.fi-btn-group-btn{outline:2px solid var(--primary-500);outline-offset:1px}
        {{-- Fixed widths leave room for a struck old price, so the switch moves nothing. --}}
        .domains-move table{width:100%;table-layout:fixed;font-variant-numeric:tabular-nums}.domains-move :is(th,td){padding:10px 0 10px 12px;border-bottom:1px solid var(--move-rule);text-align:end;font-weight:400;color:var(--move-quiet)}.domains-move td:nth-child(2){color:inherit;word-spacing:5px}
        .domains-move thead th{width:24%;padding-top:0;font-size:13px;vertical-align:bottom}.domains-move thead th:first-child{width:21%}.domains-move thead th:nth-child(2){width:31%}
        .domains-move tr>:first-child{padding-inline-start:0;text-align:start}.domains-move s{color:var(--move-quiet)}.domains-move p{color:var(--move-quiet)}.domains-move p.domains-status{display:flex;align-items:flex-start;color:inherit;font-weight:600;text-wrap:balance}.domains-move p.domains-status::before{margin-top:2px}
        .domains-move td.domains-amount-success{color:var(--success-600);font-weight:600}.domains-move td.domains-amount-danger{color:var(--danger-600)}.dark .domains-move td.domains-amount-success{color:var(--success-400)}.dark .domains-move td.domains-amount-danger{color:var(--danger-400)}
        @media(max-width:40rem){.domains-move table{font-size:13px}.domains-move :is(th,td){padding-inline-start:8px}.domains-move thead th{width:19%;font-size:12.5px}.domains-move thead th:first-child{width:24%}.domains-move thead th:nth-child(2){width:33%}.domains-move thead th:last-child{width:24%}}
    </style>
    <div class="domains-sell">
        @if($this->canEdit() && $this->binding() !== null && !$this->readable())
            <form wire:submit="addEnding" class="domains-sell-add">
                <x-filament::input.wrapper><x-filament::input type="text" wire:model="newEnding" placeholder=".com" aria-label="TLD" /></x-filament::input.wrapper>
                <x-filament::button type="submit" color="gray">Add TLD</x-filament::button>
            </form>
        @endif
        {{ $this->content }}
    </div>
</x-filament-panels::page>
