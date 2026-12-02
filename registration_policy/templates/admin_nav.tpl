<style>
/* registration_policy admin UI (v1.7.0): layout glue only — the visual
   parts themselves are frio/Bootstrap components (nav-tabs, panel,
   label, btn, table), so the pages sit naturally in the admin theme.
   This block renders on every section page via $nav_html. */
.regpol-tabs { display:flex; flex-wrap:wrap; align-items:flex-end; margin-bottom:15px; }
.regpol-tabs > li { float:none; }
.regpol-tabs > li.regpol-group { padding:10px 4px 8px 12px; color:#777; font-size:11px;
    text-transform:uppercase; letter-spacing:.05em; }
.regpol-tabs > li.regpol-group:first-child { padding-left:2px; }
.regpol-stat-value { font-size:20px; font-weight:600; }
.regpol-ft-bar { margin:10px 0; }
.regpol-ft-bar input, .regpol-ft-bar select { padding:4px 8px; border:1px solid #ccc;
    border-radius:4px; margin-right:4px; }
.regpol-pager { margin-top:10px; }
@media (max-width: 640px) {
    .regpol-tabs > li.regpol-group { flex-basis:100%; padding-top:8px; }
}
</style>
<ul class="nav nav-tabs regpol-tabs">
    {{foreach $nav_groups as $group}}
        {{if $group.label}}<li class="regpol-group"><span>{{$group.label}}</span></li>{{/if}}
        {{foreach $group.items as $item}}
        <li{{if $item.active}} class="active"{{/if}}><a href="/registration_policy/{{$item.key}}">{{$item.label}}</a></li>
        {{/foreach}}
    {{/foreach}}
</ul>
