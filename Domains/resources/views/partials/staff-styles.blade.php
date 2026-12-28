{{-- MIT, Copyright (c) 2026 Autonomic Engineering. Staff page layout that holds without a skin. Unlayered, so it sits over Filament; a skin's own rules on these classes are more specific. --}}
<style>
.tippy-box[data-theme~="domains-help"]:not([data-theme~="light"]){--tooltip-bg:var(--panel-card-2)}
{{-- Filament reverses end-aligned footers. Keep the configured Cancel-first DOM and keyboard order visible. --}}
.domains-dialog .fi-modal-footer:is(.fi-align-end,.fi-align-right) .fi-modal-footer-actions{flex-direction:row;justify-content:flex-end}
{{-- Leave space for the sticky actions when the browser reveals a required field. --}}
.fi-modal-has-sticky-footer .domains-dialog{scroll-padding-block:3rem 7rem}
@media(max-width:639px){.fi-modal-has-sticky-footer .domains-dialog:not(.domains-price-dialog){scroll-padding-block-end:11rem}}
{{-- A full-screen form reads as one column, with its buttons under the fields. Filament gives it no scrolling of its own. --}}
.fi-width-screen>.fi-modal-window-ctn>.domains-dialog{overflow-y:auto}
.fi-width-screen>.fi-modal-window-ctn>.domains-dialog :is(.fi-modal-header,.fi-modal-content,.fi-modal-footer){max-width:var(--container-2xl);width:100%;margin-inline:auto}
{{-- Phones: dialog buttons stack full width with the saving action on top; Cancel stays first for keyboards. --}}
@media (max-width:639px){.domains-dialog .fi-modal-footer .fi-modal-footer-actions,.domains-dialog .fi-modal-footer:is(.fi-align-end,.fi-align-right) .fi-modal-footer-actions{display:flex;flex-direction:column-reverse;align-items:stretch}.domains-dialog .fi-modal-footer-actions>*{width:100%}}
.domains-mono,.domains-wrap,.domains-panel-head-title,.domains-row .fi-in-entry-content-col{overflow-wrap:anywhere}
{{-- The invoice keeps its due date beside it; on a phone what follows the head's link has its own line. --}}
.domains-panel-head-group{display:inline-flex;flex-wrap:wrap;align-items:center;gap:4px 12px}@media(max-width:639px){.domains-panel-head-group:has(.domains-panel-link)~.domains-panel-head-group{flex-basis:100%}}
.domains-panel-head-group:has([data-domains-phone]),[data-domains-wide]+[data-domains-phone]{display:none}@media(max-width:639px){.domains-panel-head-group:has([data-domains-phone]){display:inline-flex}.domains-panel-head-group:has(.fi-btn[data-domains-phone]){margin-top:8px}.domains-panel-head-group:has([data-domains-phone]~[data-domains-phone]){display:flex}[data-domains-wide]{display:none}[data-domains-wide]+[data-domains-phone]{display:inline}}
{{-- Named domain facts sit above their values, with the instruction on its own line. --}}
@media(min-width:640px){.domains-panel-page-head>div:has(.domains-panel-strip){flex:1;min-width:0}}
.fi-header-subheading:has(>.domains-panel-strip){max-width:none}
.domains-panel-head-line.domains-panel-strip{display:flex;flex-wrap:wrap;gap:12px 48px;margin-top:6px;clip-path:inset(-4px)}
.domains-panel-strip .domains-panel-head-group{display:contents}
.domains-panel-strip .domains-panel-head-fact{display:flex;flex-direction:column;align-items:start;position:relative;font-size:13px;line-height:20px;overflow-wrap:anywhere}
.domains-panel-strip .domains-panel-head-fact:before{content:"";position:absolute;inset-block:0;left:-24px;border-left:1px solid var(--panel-line-soft,currentColor)}
.domains-panel-strip .domains-panel-head-fact>*{font-size:14px;line-height:28px}
.domains-panel-strip .domains-panel-head-fact>:is(time,.domains-panel-fact,.domains-panel-plain),.domains-panel-strip :is(.domains-panel-head-detail,.domains-panel-head-note){color:var(--panel-fg,inherit)}
.domains-panel-strip .domains-panel-link{font-weight:400;text-decoration:none}.domains-panel-strip [data-domains-key=invoice]{white-space:nowrap}.domains-panel-nw{display:inline-flex;align-items:center;gap:6px}
.domains-panel-strip :is(.domains-panel-head-detail,.domains-panel-head-note){display:flex;flex-wrap:wrap;column-gap:8px;flex-basis:100%;overflow-wrap:anywhere;line-height:22px}
@media(max-width:639px){
.domains-panel-head-line.domains-panel-strip{display:grid;grid-template-columns:fit-content(50%) minmax(0,1fr);column-gap:16px;align-items:start}
.domains-panel-strip .domains-panel-head-fact:before{content:none}
.domains-panel-strip :is(.domains-panel-head-detail,.domains-panel-head-note){grid-column:1/-1}
}
{{-- Why a TLD is not for sale reads like the line under a state's mark. The badge after a title wraps to the title's own edge. --}}
.domains-panel-row[id$=-notice-sales]>.domains-panel-row-v>[data-domains-kind=fact]{padding-inline-start:21px;color:var(--panel-fg-3,var(--gray-400));font-size:13px;line-height:18px}
.fi-header-heading .domains-panel-head-title:has(+.domains-demo-tag){margin-inline-end:8px}.fi-header-heading .domains-panel-head-title+.domains-demo-tag{margin-inline-start:0}
{{-- A time stays with its AM or PM and its zone. --}}
:is(.domains-page-list,.domains-page-history,.domains-page-settings,.domains-page-detail,.domains-dialog,.domains-panel-val) time{white-space:nowrap}
.domains-title{display:inline-flex;flex-wrap:wrap;align-items:center;gap:.5rem;min-width:0}
{{-- Not read and other calm words: the panel's muted gray, the same tone as a gray fact value. --}}
.domains .domains-muted{color:var(--e-muted,var(--gray-400))}
{{-- Complimentary domains under Email verified, a form row apart like the toggles above it; a long last-change reason in its confirm wraps. --}}
.domains-comp{margin-top:calc(var(--spacing,.25rem)*4)}
.domains-comp-last{display:block;margin-top:.5rem;overflow-wrap:anywhere}
.domains-missing-mark{display:inline-block;width:14px;height:16px;flex:none;vertical-align:middle;color:inherit}
.domains-missing{display:inline-flex;align-items:center;gap:.375rem;color:var(--panel-err,var(--danger-600));font-weight:600}
.domains-missing--calm{color:var(--panel-fg-3,var(--gray-500));font-weight:500}
.domains-missing__cause{margin-inline-start:.5rem;color:var(--panel-fg-2,var(--gray-500))}
.domains-note{min-width:14rem;max-width:24rem;overflow-wrap:anywhere}
.domains-reasons{display:grid;gap:.5rem;overflow-wrap:anywhere}
.domains-price-notices{display:grid;gap:.5rem;margin-block-end:.75rem;white-space:normal;overflow-wrap:anywhere}
.domains-sell-table .fi-ta-table td .fi-ta-text-has-descriptions{display:flex;flex-direction:row;align-items:center;gap:6px;padding-block-end:9px}
.domains-sell-table .fi-ta-table td .fi-ta-text-has-descriptions.fi-align-end{justify-content:end}
.domains-sell-table .fi-ta-text-description{white-space:nowrap;font-size:13px}
.domains-sell-table .domains-demo-tag{margin-inline-start:.375rem;padding:1px 4px;border-radius:.25rem;font-size:.75rem}
.domains-price-preview{overflow-x:auto}
.domains-price-preview table{width:100%;font-variant-numeric:tabular-nums;font-size:14px;line-height:20px}
.domains-price-preview table :is(th,td){text-align:end;white-space:nowrap;padding:9px 6px;border-block-start:1px solid var(--panel-line-soft,color-mix(in srgb,currentColor 14%,transparent));font-weight:400}
.domains-price-preview table tr>:first-child{text-align:start;padding-inline-start:2px}
.domains-price-preview .domains-price-head th{font-size:13px;color:var(--panel-fg-2,inherit)}
.domains-price-preview table .domains-price-value,.domains-price-preview table .domains-price-gain{font-weight:600}
.domains-price-loss{color:var(--danger-600)}
.dark .domains-price-loss{color:var(--danger-400)}
.domains-price-preview .domains-price-gain{color:var(--panel-ok,var(--success-600))}
.domains-price-preview table :is(.domains-price-account,.domains-price-note){white-space:normal;overflow-wrap:anywhere;padding-block:12px}
.domains-price-preview table .domains-price-note{font-size:13px;padding-block-start:0;border:0}
.domains-price-seller{float:inline-end;font-size:13px}
.domains-price-terms summary{cursor:pointer;padding-block:12px;border-top:1px solid var(--panel-line-soft,currentColor)}
.domains-price-terms summary:focus-visible{outline:2px solid var(--primary-500)}
.domains-panel-partial>.domains-price-preview{padding-inline:24px}
.fi-modal-window.domains-dialog.domains-price-dialog .fi-modal-footer .fi-modal-footer-actions{flex-direction:row;justify-content:flex-end}
.domains-price-dialog .fi-modal-icon-ctn{display:none}
.domains-price-dialog .fi-modal-content .fi-sc{row-gap:12px}
.domains-price-dialog .fi-modal-content .fi-fo-field{gap:6px}
.domains-price-dialog .fi-modal-content .fi-fo-field-label{font-size:13px}
.domains-price-dialog .fi-modal-content .domains-price-terms summary{padding-block:8px}
.domains-fee-pair>.fi-sc{align-items:end}
.domains-price-preview .domains-help-beside>.fi-icon-btn.domains-help{min-width:22px;width:22px;height:22px;min-height:22px;margin:0}
.domains-price-preview .domains-help-beside{display:inline-flex;align-items:center;justify-content:flex-end;gap:4px;padding:0}
.domains-price-preview table .domains-price-account .fi-link{min-height:0}
.domains-price-preview table .domains-price-account .domains-sub{margin-top:3px}
.fi-modal-window.domains-dialog.domains-price-dialog .fi-modal-footer .fi-modal-footer-actions>*{width:auto}
@media(max-width:639px){
    .domains-panel-partial>.domains-price-preview{padding-inline:12px}
    .domains-price-dialog .domains-price-preview{margin-inline:-12px}
    .domains-price-dialog .domains-price-preview table :is(th,td){padding-inline:2px;font-size:12.5px}
    .domains-price-dialog .fi-modal-content>.fi-sc{row-gap:10px}
    .domains-price-dialog .fi-modal-content .fi-fo-field{gap:4px}
    .domains-price-dialog .fi-modal-header{padding-block-start:16px}
    .domains-price-dialog .fi-modal-content .fi-fo-field .fi-fo-radio{gap:8px}
    .domains-price-preview table :is(th,td){padding-inline:3px;font-size:13px}
    .domains-price-preview table th,.domains-price-preview table td[colspan]{white-space:normal}
    .domains-price-preview table .domains-price-head th{font-size:12px}
    .domains-price-preview table .domains-help-beside{gap:2px;white-space:nowrap}
}
{{-- Columns size to content. Values and people's names stay whole on one line, and only a linked
   name or note shortens with "..." (the record it opens shows it in full). --}}
.domains-line{display:block;white-space:nowrap}
{{-- A person's name stays on one line and stops at about 24 characters with '...'; the cell's title holds the full name. --}}
.fi-ta-text-item.domains-person,.domains-person>.fi-ta-text-item{max-width:24ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.domains-cut{display:block;white-space:normal;overflow-wrap:break-word}
.domains-name-cell{display:block;white-space:nowrap}
.domains-list-note{white-space:normal}
a :is(.domains-name-cell,.domains-list-note),a :is(.domains-name-cell,.domains-list-note)>.fi-ta-text-item{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
{{-- Filament draws each table text item as a line-clamp -webkit-box, which paints no "...". Ours are plain blocks. --}}
{{-- Column::whole(): on a phone the name keeps its width cap but wraps there instead of being cut. --}}
@media(max-width:39.99rem){a .domains-name-whole,a .domains-name-whole>.fi-ta-text-item,.domains-name-whole,.domains-name-whole>.fi-ta-text-item{white-space:normal;overflow:visible;text-overflow:clip}.domains-name-whole .domains-dn{display:inline-block;white-space:normal;overflow-wrap:break-word}.domains-name-whole .domains-dn-head{overflow:visible}}
.fi-ta-text-item:is(.domains-cut,.domains-line,.domains-name-cell):not(.domains-note-two,.fi-bulleted li.fi-ta-text-item),:is(.domains-cut,.domains-line,.domains-name-cell)>.fi-ta-text-item:not(.fi-bulleted li.fi-ta-text-item){display:block}
[data-domains-table] .fi-ta-table{table-layout:auto;width:100%}
{{-- The pinned cells' background: the skin's card, else stock Filament's table surface. --}}
[data-domains-table]{--domains-surface:var(--panel-card,#fff)}[data-domains-table]:where(.dark *){--domains-surface:var(--panel-card,var(--gray-900))}
{{-- A staff row is one line, 44px: 20px of text, 12px above and 11px below, and the 1px line between rows. --}}
[data-domains-table] .fi-ta-row>td .fi-ta-text{padding-block:12px 11px}
[data-domains-table] .fi-ta-row>td :is(.fi-ta-text,.fi-ta-text-item,.domains-panel-val){line-height:20px}
.fi-ta-row:hover .domains-identity{text-decoration:underline;text-underline-offset:3px}
[data-domains-table] .domains-identity .domains-panel-val>:not(.domains-panel-sub) :is(.domains-panel-fact,.domains-panel-plain),[data-domains-table] .domains-identity .domains-panel-val>:is(.domains-panel-fact,.domains-panel-plain){color:inherit;font-weight:inherit}
.fi-ac.domains-form-end{display:flex;flex-flow:row wrap;justify-content:flex-start;align-items:center;gap:12px}
[data-domains-table] .fi-ta-header-cell{white-space:nowrap}
{{-- A linked name or note keeps its full width while the row has room, and shortens with '...' only when it has none. --}}
[data-domains-table] td:has(a .domains-list-note)>*{display:grid;grid-template-columns:minmax(0,max-content)}
{{-- Narrower than the default columns, the table scrolls inside its surface. The identity column stays put, and
   once the rows have scrolled under it, it casts an edge shadow. Browsers without scroll timelines skip the shadow. --}}
[data-domains-table] .fi-ta-content-ctn{overflow-x:auto}
@media(max-width:1279px){[data-domains-table] .fi-ta-table{width:max-content;min-width:100%}}
{{-- Every column but Note sizes to its content on one line. Note takes only the room left:
   it shortens with '...' and the reveal shows it in full. A domain name caps itself (DomainName::cell). --}}
@media(min-width:1280px){[data-domains-table] td.domains-note-cell{width:100%;min-width:8rem}}
@media(max-width:1279px){[data-domains-table] td.domains-note-cell>*{max-width:24rem}}
[data-domains-table] .domains-list-note,[data-domains-table] .domains-list-note>.fi-ta-text-item{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
{{-- The Domains list's Note takes a second line, so the time of the next check stays readable. --}}
[data-domains-table] .fi-ta-row>td .domains-note-two.fi-ta-text{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;white-space:normal;margin-block:12px 11px;padding-block:0}
{{-- The shared admin CSS gives a clamped note margin instead of padding; a one-line note keeps the cell padding, so the row stays 44px. --}}
[data-domains-table] .fi-ta-cell .domains-list-note{margin-block:0}
td.domains-history-detail{min-width:20rem}
[data-domains-table] .domains-note{min-width:0;max-width:none}
[data-domains-table] :is(.fi-ta-row>td,.fi-ta-table>thead>tr>th):first-child{position:sticky;inset-inline-start:0;z-index:1;background:var(--domains-surface)}
[data-domains-table] :is(.fi-ta-row>td,.fi-ta-table>thead>tr>th):first-child:has(input[type=checkbox])+:is(td,th){position:sticky;inset-inline-start:44px;z-index:1;background:var(--domains-surface)}
@keyframes domains-edge{from{box-shadow:none}to{box-shadow:8px 0 8px -8px rgb(0 0 0/.6)}}
@supports (animation-timeline:scroll()){
 [data-domains-table] :is(.fi-ta-row>td,.fi-ta-table>thead>tr>th):first-child:not(:has(input[type=checkbox])),
 [data-domains-table] :is(.fi-ta-row>td,.fi-ta-table>thead>tr>th):first-child:has(input[type=checkbox])+:is(td,th){animation:domains-edge linear both;animation-timeline:scroll(nearest inline);animation-range:0 24px}
}
{{-- Keyboard focus on a cut text, or on the row link around it, shows the whole text over the page (staff-reveal), so no cell or row changes size. --}}
.domains-reveal{position:fixed;z-index:60;max-width:min(24rem,calc(100vw - 16px));max-height:calc(100vh - 16px);max-height:calc(100dvh - 16px);overflow-y:auto;overscroll-behavior:contain;padding:6px 10px;border:1px solid var(--panel-line,color-mix(in srgb,currentColor 20%,transparent));border-radius:6px;background:var(--panel-card-2,#fff);color:var(--panel-fg,#111827);box-shadow:0 4px 12px rgb(0 0 0/.2);font-size:.875rem;line-height:1.25rem;white-space:pre-line;overflow-wrap:anywhere;pointer-events:none}
.dark .domains-reveal{background:var(--panel-card-2,#18181b);color:var(--panel-fg,#fff)}
.domains-reveal[hidden]{display:none}
.domains-reveal[data-domains-scroll]{pointer-events:auto}
.domains-line.fi-ta-text-has-descriptions{display:flex;align-items:baseline;gap:.375rem}.domains-line.fi-ta-text-has-descriptions>.fi-ta-text-item{flex:none}.domains-line.fi-ta-text-has-descriptions>.fi-ta-text-description{min-width:0}
.domains-money{font-variant-numeric:tabular-nums;white-space:nowrap}.fi-ta-cell .domains-money{text-align:end}
.domains-panel-page-head .fi-ac{flex-wrap:wrap}
@media (min-width:40rem){.domains-panel-page-head{flex-wrap:wrap!important}.domains-panel-page-head>div:first-child{min-width:0}}
{{-- Keep the parent link available before the title on phones. --}}
@media (max-width:39.99rem){.domains-panel-page-head .fi-breadcrumbs{display:block}}
@media (pointer:coarse), (max-width:39.99rem){
    .domains-panel-page-head .fi-breadcrumbs a{position:relative;display:inline-flex;align-items:center;min-height:44px}
    .domains-panel-page-head .fi-breadcrumbs a::after{content:"";position:absolute;inset:0 min(0px,(100% - 44px)/2)}
}
.domains-small{font-size:.75rem;opacity:.75}
.domains-nowrap{white-space:nowrap}
.domains-blocked{opacity:.6;cursor:not-allowed}
.domains-row-target{scroll-margin-top:5rem;box-shadow:inset 2px 0 var(--primary-500);background:color-mix(in srgb,var(--primary-500) 10%,transparent)}
{{-- Shared customer mark shapes, resolved through native panel and optional skin tokens. --}}
.domains-status { display:inline-flex;align-items:center;--domains-fg:var(--panel-fg,inherit);--domains-off:var(--panel-fg-3,var(--gray-400));--domains-ok:var(--success-500);--domains-prog:var(--panel-cyan,var(--info-500));--domains-warn:var(--panel-warn,var(--warning-500));--domains-err:var(--panel-err,var(--danger-500));color:var(--domains-fg) }
.domains-status { gap: .4375rem; padding: 0; border-radius: 0; font-size: inherit; font-weight: 500; line-height: inherit; background: none; --domains-mark: var(--domains-off); }
.domains-status::before { width: 14px; height: 16px; flex: none; border-radius: 0; background: var(--domains-mark);
    mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cpath d='M8 1 15 5v8l-7 4-7-4V5z' fill='none' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3Cpath d='M5.6 9h4.8' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3C/svg%3E") center / contain no-repeat; }
.domains-status.domains-tone-ok { color: var(--domains-fg); --domains-mark: var(--domains-ok); }
.domains-status.domains-tone-prog { --domains-mark: var(--domains-prog); }
.domains-status.domains-tone-warn { --domains-mark: var(--domains-warn); }
.domains-status.domains-tone-err { --domains-mark: var(--domains-err); }
.domains-status.domains-tone-ok::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M4.9 9.3 7 11.4l4.1-4.7' fill='none' stroke='black' stroke-width='1.7' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains-status.domains-tone-prog::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cpath d='M8 1 15 5v8l-7 4-7-4V5z' fill='none' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3Ccircle cx='8' cy='9' r='2'/%3E%3C/svg%3E"); }
.domains-status.domains-tone-warn::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M8 5.4v4.2' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3Ccircle cx='8' cy='12.4' r='1.1'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains-status.domains-tone-err::before { mask-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 18'%3E%3Cmask id='m'%3E%3Crect width='16' height='18' fill='white'/%3E%3Cpath d='M5.7 6.7l4.6 4.6M10.3 6.7l-4.6 4.6' stroke='black' stroke-width='1.7' stroke-linecap='round'/%3E%3C/mask%3E%3Cpath mask='url(%23m)' d='M8 1 15 5v8l-7 4-7-4V5z' stroke='black' stroke-width='1.4' stroke-linejoin='round'/%3E%3C/svg%3E"); }
.domains-status::before { content:"" }
.domains-status.domains-tone-warn { color:var(--domains-warn) }
.domains-status.domains-tone-err { color:var(--domains-err) }
.domains-status.domains-tone-off { color:var(--domains-off);--domains-mark:var(--domains-off) }
{{-- Shared Blade facts and tables use the same sheet structure as native Filament rows.
   These neutral fallbacks also work without a panel skin. --}}
.domains-sec .domains{min-width:0}
.domains-sec .domains-card{margin:0}
{{-- The label column of every row and of the fields under it: its longest label with a "?" fits on a full sheet, and a narrow sheet leaves the room to the values. A skin can set it. --}}
:where(:root){--panel-label:clamp(160px,28%,188px)}
.domains-sec .domains-card>div{display:grid;grid-template-columns:var(--panel-label) minmax(0,1fr);gap:16px;align-items:start;min-height:44px;padding:8px 24px;border-top:1px solid var(--panel-line-soft,color-mix(in srgb,currentColor 20%,transparent))}
.domains-sec .domains-card dt{font-weight:400;color:var(--panel-fg-2,inherit)}
.domains-sec .domains-card dd{color:var(--panel-fg,inherit);margin:0;min-width:0;overflow-wrap:anywhere}
.domains-sec .domains-card .domains-mono{font-family:var(--panel-font-mono,ui-monospace,monospace);font-weight:600}
.domains-sub{display:block;margin-top:3px;font-size:.75rem;line-height:1.125rem;color:var(--panel-fg-2,inherit)}
.domains-hint{margin:6px 24px;font-size:.75rem;line-height:1.125rem;color:var(--panel-fg-2,inherit)}
.domains-h3{margin:12px 24px 8px;font-size:.875rem;font-weight:600}
.domains-tablewrap{max-width:100%;overflow-x:auto}
.domains-tbl{width:100%;border-collapse:collapse;font-size:.875rem}
.domains-tbl th{padding:8px 12px;text-align:start;font-weight:500;color:var(--panel-fg-2,inherit)}
.domains-tbl td{padding:8px 12px;vertical-align:top;overflow-wrap:anywhere}
.domains-tbl tbody tr{border-top:1px solid var(--panel-line-soft,color-mix(in srgb,currentColor 20%,transparent))}
.domains-tbl .domains-money,.domains-table .domains-money{text-align:end}
@media(max-width:40rem){.domains-sec .domains-card>div{grid-template-columns:minmax(0,1fr);gap:4px;padding:8px 16px}.domains-sec .fi-section-footer{padding-inline:16px}.domains-sec :is(.domains-hint,.domains-h3){margin-inline:16px}}
.domains-table-wrap{max-width:100%;overflow-x:auto}
.domains-table{width:100%;border-collapse:collapse;font-size:.875rem}
.domains-table th{padding:8px 12px;text-align:start;white-space:nowrap;font-weight:500}
.domains-table td{padding:8px 12px;vertical-align:top}
.domains-table tbody tr{border-top:1px solid color-mix(in srgb,currentColor 20%,transparent)}
.domains-space{margin-top:.75rem}
.domains-list{list-style:disc;padding-inline-start:1.25rem}
.domains-scroll{max-height:24rem;overflow:auto}
.domains-scroll-short{max-height:8rem}
.domains-disclosure{cursor:pointer}
.domains-total{display:block;font-size:1.5rem;font-weight:600;line-height:1.25;font-variant-numeric:tabular-nums}

{{-- Panel pieces (Value, Row, SettingsRow, Trace) without a skin: stacked lines on phones, the sheet's label, value and
   action columns from 40rem. Zero specificity, so a skin's rules win whatever order the sheets load in. --}}
:where(.domains-panel-val){display:grid;gap:2px;min-width:0}
:where(.domains-panel-sub){font-size:.75rem;line-height:1.125rem;color:var(--panel-fg-2,inherit)}
:where(.domains-panel-fact[data-domains-fact=host],.domains-panel-fact[data-domains-fact=code]){font-family:var(--panel-font-mono,ui-monospace,monospace)}
:where(.domains-panel-fact[data-domains-fact=money],.domains-panel-fact[data-domains-fact=count]){font-variant-numeric:tabular-nums}
:where(.domains-panel-st){font-weight:500}
:where(.domains-panel-row){display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 16px;align-items:center;min-height:44px;padding:8px 0;border-top:1px solid var(--panel-line-soft,color-mix(in srgb,currentColor 20%,transparent))}
:where(.domains-panel-row-k){grid-column:1/-1;min-width:0;color:var(--panel-fg-2,inherit)}
:where(.domains-panel-row-v){min-width:0;overflow-wrap:anywhere}
.domains-panel-row-v .domains-demo-tag{display:inline-block;margin-inline-start:8px;padding:0 5px;border-radius:4px;font-size:11px;font-weight:500;line-height:16px;white-space:nowrap;vertical-align:1px}
{{-- The history rail can leave the DNS row as narrow as a phone even on a desktop. --}}
:where(.domains-panel-row:has(.domains-places)){container:domains-dns / inline-size}
:where(.domains-places){display:grid;margin:0;padding:0;list-style:none}
:where(.domains-panel-row-v:has(>.domains-places)){grid-column:2/-1}
:where(.domains-places>li){display:grid;grid-template-columns:minmax(0,12.5rem) minmax(0,1fr) auto;column-gap:16px;align-items:center;min-height:44px;padding:6px 0}
:where(.domains-places>li+li){border-top:1px dashed var(--panel-line-soft,color-mix(in srgb,currentColor 20%,transparent))}
:where(.domains-places .domains-muted){color:var(--panel-fg-2,inherit)}
:where(.domains-places .domains-panel-sub){display:block}.domains-panel-sub[data-domains-tone=warn]{color:var(--panel-warn,var(--warning-500))}
:where(.domains-places .domains-row__a,.domains-places .domains-row__a .fi-ac){display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:12px}
@container domains-dns (max-width:39.99rem){
    :where(.domains-panel-row-v:has(>.domains-places)){grid-column:1/-1}
    :where(.domains-places>li){grid-template-columns:minmax(0,1fr) auto}
    :where(.domains-places>li>:nth-child(2)){grid-area:2/1}
    :where(.domains-places>li>.domains-row__a){grid-area:1/2/span 2}
}
:where(.domains-panel-row-a,.domains-panel-row-a .fi-ac){display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:12px}
:where(.domains-panel-row-a:empty){display:none}
:where(.domains-panel-row-a a.fi-ac-link-action){min-width:24px;min-height:24px}
:where(.domains-panel-row-a a.fi-ac-link-action>.fi-link-label){align-self:center}
@media (pointer:coarse), (max-width:39.99rem){
    :where(.domains-panel-row-a a.fi-ac-link-action){min-width:44px;min-height:44px}
}
{{-- Put navigation below the value so it never takes width from the name. The label stays in its usual column. --}}
.domains-panel-row[data-domains-row=fact]:has(>.domains-panel-row-a a.fi-ac-link-action[href])>:is(.domains-panel-row-v,.domains-panel-row-a){grid-column:2/-1}
.domains-panel-row[data-domains-row=fact]>.domains-panel-row-a:has(a.fi-ac-link-action[href]){justify-self:start;justify-content:flex-start}
@media(max-width:39.99rem){
    .domains-panel-row[data-domains-row=fact]:has(>.domains-panel-row-a a.fi-ac-link-action[href])>:is(.domains-panel-row-v,.domains-panel-row-a){grid-column:1/-1}
}
{{-- One action on a phone sits beside the label and the value, centred on the row. Real specificity, so a skin can't put it back beside the value alone. --}}
@media(max-width:39.99rem){.domains-sheet .domains-panel-row:not([data-domains-actions],[data-domains-row=notice],:has(.domains-choose-dns),:has(>.domains-panel-row-a a.fi-ac-link-action[href])):has(>.domains-panel-row-a:not(:empty))>.domains-panel-row-k{grid-column:1}
.domains-sheet .domains-panel-row:not([data-domains-actions],[data-domains-row=notice],:has(.domains-choose-dns),:has(>.domains-panel-row-a a.fi-ac-link-action[href]))>.domains-panel-row-a:not(:empty){grid-area:1/2/span 2;align-self:center}}
{{-- Two actions on a phone: their own line under the value, from the left. Real specificity, so a skin's end alignment can't put them back beside the value. --}}
{{-- Beside its checks on a small laptop a sheet has no room for a value and two buttons, or for the long API calls line and one, so the buttons stand under the value. --}}
@media(min-width:68.75rem) and (max-width:79.99rem){.domains-split .domains-panel-row:is([data-domains-actions],[id$=row-api-calls]):not([data-domains-row=notice]){row-gap:8px}
.domains-split .domains-panel-row:is([data-domains-actions],[id$=row-api-calls]):not([data-domains-row=notice])>:is(.domains-panel-row-v,.domains-panel-row-a){grid-column:2/-1}
.domains-split .domains-panel-row:is([data-domains-actions],[id$=row-api-calls]):not([data-domains-row=notice])>.domains-panel-row-a,.domains-split .domains-panel-row:is([data-domains-actions],[id$=row-api-calls]):not([data-domains-row=notice])>.domains-panel-row-a .fi-ac{justify-content:flex-start}}
@media(max-width:39.99rem){.domains-panel-row[data-domains-actions]>.domains-panel-row-a,.domains-panel-row[data-domains-actions]>.domains-panel-row-a .fi-ac{grid-column:1/-1;justify-content:flex-start}
.domains-panel-row[data-domains-actions]:not([data-domains-row=notice])>.domains-panel-row-a{margin-top:6px}}
:where(.domains-panel-nw){white-space:nowrap}:where(.domains-panel-nw .domains-help){display:inline-flex;vertical-align:middle}
:where(.domains-panel-blocked){cursor:not-allowed}
@media(min-width:40rem){:where(.domains-panel-row){grid-template-columns:var(--panel-label) minmax(0,1fr) auto}:where(.domains-panel-row-k){grid-column:auto}}
:where(.domains-panel-row[data-domains-row=notice]){grid-template-columns:minmax(0,1fr) auto}
{{-- A hold on the whole page is one notice under the page head: its state mark and a 1px edge in the state's tone, no
   tint. A line without a mark is a job the head's own state already names. The edge replaces the row's divider. Real specificity, so a skin's notice divider can't draw inside it. --}}
.domains-page-notice{--domains-edge:var(--panel-line,color-mix(in srgb,currentColor 20%,transparent));border:1px solid var(--domains-edge);border-radius:8px}
.domains-page-notice:has(.domains-panel-st[data-domains-tone=prog]){--domains-edge:var(--panel-cyan,var(--info-500))}
.domains-page-notice:has(:is(.domains-panel-st[data-domains-tone=warn],.domains-panel-val[data-domains-kind=fact])){--domains-edge:var(--panel-warn,var(--warning-500))}
.domains-page-notice:has(.domains-panel-st[data-domains-tone=err]){--domains-edge:var(--panel-err,var(--danger-500))}
.domains-page-notice .domains-panel-row[data-domains-row=notice]{border:0;padding:12px 16px}
.domains-page-notice>.fi-sc{gap:0}
.domains-page-notice .fi-grid-col+.fi-grid-col .domains-panel-row[data-domains-row=notice]{padding-top:0;min-height:0}
{{-- Below 640px a notice's action goes under its sentence at full touch size: from where the sentence starts in the page's own notice, in the rows' action column inside a sheet.
   Real specificity, so a skin's two-column row can't keep it beside the sentence. --}}
@media(max-width:39.99rem){.domains-panel-row[data-domains-row=notice]{grid-template-columns:minmax(0,1fr);row-gap:10px}
.domains-panel-row[data-domains-row=notice]>.domains-panel-row-a,.domains-panel-row[data-domains-row=notice]>.domains-panel-row-a .fi-ac{grid-column:1/-1;justify-content:flex-start;justify-self:start}
.domains-panel-row[data-domains-row=notice]>.domains-panel-row-a .fi-ac>*{display:inline-flex;align-items:center;min-height:44px}
:where(.domains-panel-row[data-domains-row=notice]:has(.domains-panel-st)>.domains-panel-row-a){padding-inline-start:21px}
.domains-sheet .domains-panel-row[data-domains-row=notice]>.domains-panel-row-a{justify-self:end}}
{{-- On narrow screens the expiry sits under the name, leaving room for the action. --}}
.domains-sheet .domains-panel-row[data-domains-key=inventory]{grid-template-columns:minmax(0,1fr) auto;column-gap:8px;align-items:center;min-height:52px;border-top:1px solid var(--panel-line-soft);border-bottom:0;padding-block:10px}
.domains-sheet [data-domains-key=inventory]>.domains-panel-row-a{grid-column:2;grid-row:1;align-self:center}
.domains-import-pair>.fi-grid{gap:0}
.domains-sheet :is([data-domains-key=import-info],[data-domains-key=import-price]) .domains-panel-sub{font-size:13px;line-height:18px}
.domains-sheet :is([data-domains-key=import-price] .domains-panel-sub,[data-domains-key=import-warning] :is(.domains-panel-fact,.domains-panel-extra)){color:var(--panel-warn,var(--warning-500))}
.domains-import-fields,.domains-import-footer{border-top:1px solid var(--panel-line-soft)}
.domains-import-footer>.fi-grid{gap:0}
.domains-sheet .domains-import-footer .domains-panel-row[data-domains-row=notice]{border:0;padding-bottom:0;min-height:0}
.domains-import-fields,.domains-import-actions{padding:16px 24px}
.domains-sheet [data-domains-key=inventory] .domains-panel-fact{font-family:var(--panel-font-mono,ui-monospace,monospace);font-size:.95em;letter-spacing:-.01em}
.domains-sheet [data-domains-key=inventory] .domains-panel-fact li+li{font:13px/18px var(--font-sans, sans-serif);color:var(--panel-fg-2);margin-top:2px}
.domains-import-fields .fi-grid{align-items:start;row-gap:16px}
.domains-split:has(.domains-import-actions){max-width:48rem}
.domains-split:has(.domains-import-actions) .fi-section-header-heading{overflow-wrap:anywhere}
.domains-import-actions .fi-ac{flex-direction:row;justify-content:flex-start}
.domains-import-fields .fi-fo-field:has(input[type=checkbox]) .fi-fo-field-content-col{padding-inline-start:28px}
@media(min-width:40rem){
.domains-import-date{max-width:50%}
.domains-panel-row[data-domains-key=inventory] .domains-panel-val{display:grid;grid-template-columns:minmax(0,1fr) 220px;align-items:center;gap:16px}
.domains-panel-row[data-domains-key=inventory] .domains-panel-sub{color:var(--panel-fg-2);font:inherit;margin:0}
.domains-panel-row[data-domains-key=inventory] .domains-panel-row-a{min-width:80px}
.domains-sheet .domains-panel-row[data-domains-key=inventory]{grid-template-columns:minmax(0,1fr) 80px}
}
@media(max-width:39.99rem){
.domains-import-fields,.domains-import-actions{padding:16px}
.domains-sheet .domains-panel-row[data-domains-key=inventory-retry]{row-gap:8px}
.domains-sheet .domains-panel-row[data-domains-key=inventory-retry]>.domains-panel-row-a{justify-self:start}
.domains-import-pair>.fi-grid{display:flex;flex-wrap:wrap;column-gap:16px;padding-inline:16px;border-top:1px solid var(--panel-line-soft)}
.domains-import-pair>.fi-grid>.fi-grid-col{flex:1 1 max-content;min-width:calc(50% - 8px);max-width:100%}
.domains-import-pair .domains-panel-row{display:flex;flex-direction:column;align-items:start;padding-inline:0;border:0}
.domains-import-pair .domains-panel-row-v{max-width:100%}
.domains-import-pair .domains-panel-row-a{display:none}
.domains-import-actions .fi-btn{min-height:44px}
.domains-import-fields .fi-fo-field:has(input[type=checkbox]){min-height:44px}
}
{{-- A setting's switch sits right before its On or Off, and the line under them starts at the switch (Ilya, Nov 14, 2026).
   Real specificity: a skin that puts toggles in the action column must not pull it away from its word. --}}
.domains-panel-row-v[data-domains-switch]{display:grid;grid-template-columns:auto minmax(0,1fr);align-items:center;column-gap:10px;row-gap:2px}
.domains-panel-row-v[data-domains-switch]>.domains-panel-inline{grid-row:1;grid-column:1;display:flex;align-items:center}
.domains-panel-row-v[data-domains-switch]>.domains-panel-inline :is(.fi-sc-actions,.fi-ac){display:flex;margin:0;padding:0}
.domains-panel-row-v[data-domains-switch]>.domains-panel-val{display:contents}
.domains-panel-row-v[data-domains-switch]>.domains-panel-val>*{grid-column:2}
.domains-panel-row-v[data-domains-switch]>.domains-panel-val>.domains-panel-sub,.domains-panel-row-v[data-domains-switch]>.domains-panel-sub{grid-column:1/-1;margin-top:0}
{{-- A settings sheet has no rail and stops at the width it has beside one, so Edit stands near its value. --}}
.domains-page-settings .domains-sheet{max-width:792px}
{{-- Helper lines keep a readable measure on wide sheets. --}}
.domains-panel-row-v .domains-panel-sub{max-width:80ch}
:where(.domains-panel-trace){display:grid;gap:12px;margin:0;padding:0;list-style:none}
:where(.domains-panel-step){display:block}
:where(.domains-panel-step-h){display:flex;flex-wrap:wrap;align-items:baseline;gap:0 8px}
:where(.domains-panel-step-d){font-size:.75rem;line-height:1.125rem;color:var(--panel-fg-2,inherit)}
:where(.domains-panel-step-w){font-weight:500;white-space:nowrap}
{{-- A domain's history: the title opens its request in its own colour; what changed reads brighter than who and when. --}}
.domains-history .domains-history-title{display:block;color:inherit;font-weight:inherit}
a.domains-history-title:hover{text-decoration:underline;text-underline-offset:3px}
.domains-history .domains-a{color:var(--panel-cyan,var(--primary-600))}
.domains-history .domains-panel-step-d{display:block}
.domains-history .domains-history-line{color:var(--panel-fg-2,inherit);overflow-wrap:anywhere}
.domains-history .domains-mono{font-family:var(--panel-font-mono,ui-monospace,monospace)}
.domains-history-older>summary{width:fit-content;margin:14px 0 0 30px;font-size:13px;font-weight:500;color:var(--panel-cyan,var(--primary-600));cursor:pointer;list-style:none}
.domains-history-older[open]>summary{display:none}
.domains-panel-trace:has(+.domains-history-older[open])>.domains-panel-step:last-child{padding-bottom:16px}
.domains-panel-trace:has(+.domains-history-older[open])>.domains-panel-step:last-child::after{display:block}
:where(.domains-panel-step-a){display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;margin-top:4px}:where(.domains-panel-step-a:empty){display:none}
:where(.domains-panel-partial){display:block;min-width:0;overflow-wrap:anywhere}
.fi-modal-window.domains-template-dialog{width:100%;max-width:30rem}
.fi-modal-window.domains-template-dialog .fi-modal-footer-actions{justify-content:flex-end}
.domains-template-editor{padding:clamp(1rem,2vw,1.5rem)}
.domains-template-editor-footer{padding:1rem clamp(1rem,2vw,1.5rem)}
{{-- Template names end where the New registrations value starts (24px padding + the label column + 16px gap, less
   the cells' padding, so 8px more than the full 188px column), so Nameservers lines up under it. Long names wrap. Enabled keeps a gutter. --}}
.domains-template-list .fi-ta-row>td:first-child .domains-panel-val{width:196px;white-space:normal;overflow-wrap:anywhere}
.domains-template-list .fi-ta-header-cell-enabled,.domains-template-list .fi-ta-cell-enabled .fi-ta-text{padding-inline-start:24px}
.domains-cell-details{white-space:normal;overflow-wrap:anywhere}
.domains-cell-details summary{cursor:pointer}
.domains-cell-details summary .domains-panel-val{display:inline}
.domains-price-review>section{padding-block:12px;border-top:1px solid var(--panel-line-soft,currentColor)}
.domains-price-review :is(h3,p:not(:empty)){margin-block:6px}
.domains-price-review h3{font-weight:600}
.domains-template-editor:has(.domains-form-end){padding-top:0}
.domains-template-editor .domains-price-review{border-top:1px solid var(--panel-line-soft,currentColor);padding-top:6px}
.domains-template-editor .domains-sales-actions>.fi-sc{gap:12px}
.domains-template-editor .domains-space+.domains-form-end{margin-top:16px}
.domains-price-fields .fi-sc,.domains-template-editor .fi-sc{row-gap:12px}
.domains-page-history .fi-ta-cell-change .fi-ta-text{font-weight:500}
.domains-page-history .fi-ta-cell-reason .fi-ta-text{overflow-wrap:anywhere}
@media(min-width:40rem){
    :is(.domains-price-fields,#template-editor,.domains-price-dialog) .fi-fo-field:not(.fi-fo-checkbox-wrp,.domains-sales-actions *,.domains-fee-pair *){display:grid;grid-template-columns:var(--panel-label) minmax(0,1fr);gap:12px 16px;align-items:center}
    :is(.domains-price-fields,#template-editor,.domains-price-dialog) .fi-fo-field>.fi-fo-field-content-ctn{grid-column:2}
    .domains-sales-actions{display:grid;grid-template-columns:var(--panel-label) minmax(0,1fr);gap:16px;align-items:center}
    .domains-template-editor .domains-sales-actions>.fi-sc{display:flex;gap:24px}
    .domains-sales-actions::before{content:"What to sell";color:var(--panel-fg-2,inherit)}
}
@media(max-width:39.99rem){
    .domains-form-end>.domains-sub{order:-1;width:100%}
    .domains-template-editor .domains-price-preview{margin-inline:-5px}
    .domains-template-editor .domains-price-preview table :is(td,th){padding-inline:2px;font-size:12.5px}
    .domains-page-history .fi-ta-table>thead>tr{align-items:center}
    .domains-dialog.domains-template-dialog .fi-modal-footer .fi-modal-footer-actions{flex-direction:column;align-items:stretch}
    :is(.domains-template-list,.domains-registrar-list,.domains-page-history) .fi-ta-table,
    :is(.domains-template-list,.domains-registrar-list,.domains-page-history) .fi-ta-table>tbody{display:block;width:100%;min-width:0}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table>thead{position:absolute;clip-path:inset(50%);width:1px;overflow:hidden}
    .domains-page-history .fi-ta-table>thead,.domains-page-history .fi-ta-table>thead>tr{display:flex;justify-content:space-between;width:100%}
    .domains-page-history thead tr>.fi-ta-header-cell{display:flex;align-items:center;padding-block:0;line-height:20px}
    .domains-page-history thead tr>.fi-ta-header-cell:is(.fi-ta-header-cell-reason,.fi-ta-header-cell-by){display:none}
    :is(.domains-template-list,.domains-registrar-list,.domains-page-history) .fi-ta-table .fi-ta-row{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 10px;padding:12px 16px;align-items:center}
    :is(.domains-template-list,.domains-registrar-list,.domains-page-history) .fi-ta-table .fi-ta-row>td.fi-ta-cell{position:static;min-width:0;width:auto!important;height:auto!important;padding:0!important;grid-column:1/-1;white-space:normal;animation:none}
    :is(.domains-template-list,.domains-registrar-list,.domains-page-history) .fi-ta-table .fi-ta-row>td .fi-ta-text{min-height:0;white-space:normal;overflow-wrap:anywhere;padding:0;line-height:21px}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table .fi-ta-row>td .domains-panel-val{width:auto;white-space:normal;overflow-wrap:anywhere}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table .fi-ta-row>td.fi-ta-cell-name{grid-area:1/1}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table .fi-ta-row>td:is(.fi-ta-cell-status,.fi-ta-cell-enabled){grid-area:1/2;justify-self:end}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table .fi-ta-row>td[data-label]:not(.fi-ta-cell-name,.fi-ta-cell-status,.fi-ta-cell-note,.fi-ta-cell-enabled){display:flex;align-items:baseline;justify-content:space-between;gap:8px}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table td[data-label]:not(.fi-ta-cell-name,.fi-ta-cell-status,.fi-ta-cell-note,.fi-ta-cell-enabled)::before{content:attr(data-label);color:var(--panel-fg-2,inherit);font-size:13px}
    :is(.domains-template-list,.domains-registrar-list) .fi-ta-table td .fi-ta-col{width:auto;min-width:0}
    .domains-template-list .fi-ta-cell-nameservers{flex-direction:column;gap:3px!important}
    .domains-registrar-list .fi-ta-table .fi-ta-actions{justify-content:flex-end;padding:4px 0 0}
    .domains-page-history .fi-ta-table .fi-ta-row{padding-block:10px}
    .domains-page-history .fi-ta-table .fi-ta-row>td:is(.fi-ta-cell-time,.fi-ta-cell-by) .fi-ta-text{font-size:13px;color:var(--panel-fg-2,inherit)}
    .domains-page-history .fi-ta-table .fi-ta-row>td.fi-ta-cell-by{grid-column:1}
    .domains-page-history .fi-ta-table .fi-ta-row>td.fi-ta-cell-time{grid-column:2}
}
{{-- Staff holdings and requests use the full sheet for editors. A short sheet ends at its last row. --}}
.domains-split>.fi-grid{align-items:start}
.domains-panel-strip .domains-panel-head-fact:is([data-domains-key=customer],:has(>[data-domains-key=customer])){order:-1;grid-column:1/-1}
.domains-holdings-list .domains-panel-row[data-domains-row=notice] a.domains-link .domains-panel-st{color:var(--panel-cyan,var(--primary-500))}
.domains-import-search{padding:16px 24px;max-width:24rem}
.domains-sheet .domains-panel-row[data-domains-key=inventory]>.domains-panel-row-a{justify-content:flex-end;justify-self:end}
.domains-setting-editor .domains-split:has(.domains-editor-contacts){max-width:48rem}
.domains-editor{padding:24px;min-width:0}
.domains-editor .fi-grid{row-gap:16px}
.domains-contact-heading{font-size:16px;line-height:24px;font-weight:600;color:var(--panel-fg,inherit)}
.domains-editor .fi-grid-col:has(.domains-contact-address){border-top:1px solid var(--panel-line-soft);padding-top:20px;margin-top:4px}
.domains-renewal-years.fi-fo-field{padding-inline:24px;grid-template-columns:var(--panel-label) minmax(0,1fr);column-gap:16px}
.domains-renewal-years.fi-fo-field .fi-fo-field-content-col{grid-column:auto}
.domains-panel-row a.domains-link:not(:hover,:focus-visible){text-decoration:none}
.domains-panel-row .domains-panel-sub[data-domains-tone=warn] a.domains-link{text-decoration:underline;white-space:nowrap}
{{-- The skin keeps a state on one line. A row's warning may be a sentence, or stand in a narrow sheet, so it wraps before it reaches the buttons. --}}
.domains-panel-row:not([data-domains-row=notice])>.domains-panel-row-v .domains-panel-st[data-domains-tone=warn]{white-space:normal;align-items:flex-start}
.domains-panel-row:not([data-domains-row=notice])>.domains-panel-row-v .domains-panel-st[data-domains-tone=warn]::before{margin-top:2px}
.domains-panel-row[data-domains-key=refund]{row-gap:0}
.domains-panel-row[data-domains-key=refund] .domains-panel-row-a .fi-ac-link-action{min-height:0;padding:0}
.domains-editor-fields{position:relative}
.domains-editor-fields:has(.fi-fo-repeater-add)>.domains-srv-link{position:absolute;inset-inline-start:128px;bottom:0;display:flex;min-height:32px;align-items:center}
.domains-editor .fi-fo-repeater-items{gap:0}
.domains-editor .fi-fo-repeater-item{background:transparent;border:0;border-radius:0;box-shadow:none;border-top:1px solid var(--panel-line-soft)}
.domains-editor .fi-fo-repeater-item-header{gap:12px;padding:8px 0;min-height:52px}
.domains-editor .fi-fo-repeater-item-header-end-actions .fi-btn.fi-outlined.fi-color-danger{background:transparent;box-shadow:none;border:none;padding-inline:4px;width:auto;font-size:14px;color:var(--panel-err,#ff7385)}
.domains-editor .fi-fo-repeater-item-header .fi-btn.fi-color-danger:hover{text-decoration:underline}
.domains-editor .fi-fo-repeater-item-header-end-actions{margin-inline-start:auto}
.domains-editor .fi-fo-repeater-item-header-label,.domains-record-head{display:grid;grid-template-columns:72px minmax(0,1fr) minmax(0,3fr);gap:12px}
.domains-record-head{padding:0 140px 12px 0;font-size:13px;color:var(--panel-fg-2)}
.domains-editor .fi-fo-repeater-item-header-label{flex:1}
.domains-editor .fi-fo-repeater-item-header-label>span{min-width:0;overflow-wrap:anywhere}
.domains-editor .domains-editor-warning{margin-top:20px}
.domains-editor .domains-form-end{margin-top:20px}
.domains-editor .fi-fo-repeater-item-header-label{min-width:0;overflow-wrap:anywhere;white-space:normal;font-family:var(--font-mono,monospace);font-weight:400}
.domains-editor .fi-fo-repeater-item:not(.fi-collapsed) .fi-fo-repeater-item-header-label{display:none}
.domains-editor .fi-fo-repeater-item-header-collapsible-actions,.domains-editor .fi-fo-repeater-item-header-expand-action{transform:none;rotate:none}
.domains-editor .fi-fo-repeater-item-header-collapsible-actions{order:-1}
.domains-editor .fi-fo-repeater-item-header .fi-link{min-width:44px;font-size:14px;justify-content:flex-start}
@media(max-width:639px){
.domains-import-search,.domains-editor{padding:16px}
.domains-renewal-years.fi-fo-field{padding-inline:16px;grid-template-columns:minmax(0,1fr)}
.domains-record-head{display:none}
.domains-editor .fi-fo-repeater-item-header{display:grid;grid-template-columns:minmax(0,1fr);gap:4px 12px;padding:12px 0}
.domains-editor .fi-fo-repeater-item-header-label{grid-template-columns:auto minmax(0,1fr);gap:4px 12px}
.domains-editor .fi-fo-repeater-item-header-label>span:last-child{grid-column:1/-1}
.domains-editor .fi-fo-repeater-item-header-end-actions{justify-self:start;margin:0}
.domains-editor .fi-fo-repeater-item-header .fi-link,.domains-editor .fi-btn,.domains-editor-fields:has(.fi-fo-repeater-add)>.domains-srv-link{min-height:44px}
{{-- The row is still a single record link. The customer and the status share a line. Notes keep their separate request link. --}}
.domains-holdings-list [data-domains-table] .fi-ta-table,.domains-holdings-list .fi-ta-table tbody{display:block;width:100%;min-width:0}
.domains-holdings-list .fi-ta-table thead{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
.domains-holdings-list .fi-ta-row{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);padding:12px 16px;gap:4px 8px;align-items:start}
.domains-holdings-list [data-domains-table] .fi-ta-table .fi-ta-row>td.fi-ta-cell{position:static;height:auto;width:auto;min-width:0;max-width:none;padding:0;white-space:normal;overflow-wrap:anywhere}
.domains-holdings-list .fi-ta-row>td.fi-ta-cell{grid-column:1/-1}
.domains-holdings-list .fi-ta-row:has(.fi-ta-cell-created-at){grid-template-columns:minmax(0,1fr) minmax(0,55%)}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell :is(.fi-ta-text,.fi-ta-text-item,.domains-list-note){margin:0;padding:0;white-space:normal;line-height:20px;max-width:100%;overflow-wrap:anywhere}
.domains-holdings-list [data-domains-table] .fi-ta-row>td:is(.fi-ta-cell-status,.fi-ta-cell-state){grid-area:2/1}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-customer{grid-area:2/2;justify-self:end;text-align:end}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-provider-expires-at{grid-column:1}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-auto-renew{grid-column:2;justify-self:end}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell .fi-ta-col{min-height:0;padding:0}
.domains-holdings-list [data-domains-table] .fi-ta-row>td:is(.fi-ta-cell-provider-expires-at,.fi-ta-cell-auto-renew) .fi-ta-text-item:has(.domains-panel-val){display:flex;align-items:center;gap:4px}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-provider-expires-at .fi-ta-text-item:has(time,.domains-panel-st):before{content:"Expires"}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-provider-expires-at .domains-past .fi-ta-text-item:has(time):before{content:"Expired"}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-auto-renew .fi-ta-text-item:has(.domains-panel-val):not(:has([data-domains-tone=warn])):before{content:"Auto-renew"}
.domains-holdings-list [data-domains-table] .fi-ta-row>td.fi-ta-cell-created-at{grid-area:2/2;justify-self:end}
.domains-holdings-list [data-domains-table] .fi-ta-row>td:is(.fi-ta-cell-created-at,.fi-ta-cell-provider-expires-at,.fi-ta-cell-auto-renew,.fi-ta-cell-note) .fi-ta-text{font-size:13px;color:var(--panel-fg-2)}
.domains-holdings-list .domains-dn{max-width:min(32ch,100%)}
}
</style>
@include('domains::partials.domain-name-styles')
