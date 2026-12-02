<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <h3>{{$create_label}}</h3>
    <form method="post" action="/registration_policy/external">
        <input type="hidden" name="form_security_token" value="{{$form_security_token}}">
        {{include file="field_input.tpl" field=$name_field}}
        {{include file="field_input.tpl" field=$url_field}}
        {{include file="field_select.tpl" field=$action_field}}
        {{include file="field_input.tpl" field=$interval_field}}
        {{include file="field_checkbox.tpl" field=$enabled_field}}
        <button type="submit" name="regpol-submit" value="1" class="btn btn-primary">{{$save_label}}</button>
        <input type="hidden" name="regpol_source_create" value="1">
    </form>

    <h3>{{$existing_label}}</h3>
    <p class="regpol-ft-bar"></p>
    <div class="table-responsive">
    <table class="table table-striped regpol-ft">
        <thead>
            <tr><th>{{$name_label}}</th><th>{{$url_label}}</th><th>{{$action_label}}</th><th>{{$last_label}}</th><th>{{$count_label}}</th><th></th></tr>
        </thead>
        <tbody>
            {{foreach $sources as $source}}
            <tr>
                <td>{{$source.name}}</td>
                <td>{{$source.url}}</td>
                <td><span class="label {{$source.action_class}}">{{$source.action}}</span></td>
                <td>{{$source.last_fetched_at}}{{if $source.last_error}} ({{$source.last_error}}){{/if}}</td>
                <td>{{$source.entry_count}}</td>
                <td>
                    <form method="post" action="/registration_policy/external" style="display:inline">
        <input type="hidden" name="form_security_token" value="{{$form_security_token}}">
                        <input type="hidden" name="regpol_source_id" value="{{$source.id}}">
                        <input type="hidden" name="regpol_source_sync" value="1">
                        <button type="submit" name="regpol-submit" value="1" class="btn btn-default btn-xs">{{$sync_label}}</button>
                    </form>
                    <form method="post" action="/registration_policy/external" style="display:inline">
        <input type="hidden" name="form_security_token" value="{{$form_security_token}}">
                        <input type="hidden" name="regpol_source_id" value="{{$source.id}}">
                        <input type="hidden" name="regpol_source_delete" value="1">
                        <button type="submit" name="regpol-submit" value="1" class="btn btn-default btn-xs">{{$delete_label}}</button>
                    </form>
                </td>
            </tr>
            {{/foreach}}
        </tbody>
    </table>
    </div>
    <script type="text/javascript">
    document.querySelectorAll('table.regpol-ft').forEach(function (table) {
        var bar = table.previousElementSibling;
        if (!bar || !bar.classList || !bar.classList.contains('regpol-ft-bar')) {
            bar = table.parentElement ? table.parentElement.previousElementSibling : null;
        }
        var tbody = table.querySelector('tbody');
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
        var search = document.createElement('input');
        search.type = 'text'; search.placeholder = 'Search'; search.size = 24;
        bar.appendChild(search); bar.appendChild(document.createTextNode(' '));
        var selects = [];
        table.querySelectorAll('thead th').forEach(function (th, idx) {
            var seen = {};
            rows.forEach(function (r) { var c = r.children[idx]; if (c) { seen[c.textContent.trim()] = true; } });
            var vals = Object.keys(seen).filter(function (v) { return v !== ''; });
            if (vals.length >= 2 && vals.length <= 8 && vals.every(function (v) { return v.length <= 24; })) {
                var sel = document.createElement('select');
                var opt = document.createElement('option'); opt.value = ''; opt.textContent = th.textContent.trim(); sel.appendChild(opt);
                vals.sort().forEach(function (v) { var o = document.createElement('option'); o.value = v; o.textContent = v; sel.appendChild(o); });
                sel.dataset.idx = idx;
                bar.appendChild(sel); bar.appendChild(document.createTextNode(' '));
                selects.push(sel);
            }
        });
        var count = document.createElement('span');
        bar.appendChild(count);
        function apply() {
            var needle = search.value.toLowerCase(); var shown = 0;
            rows.forEach(function (r) {
                var ok = needle === '' || r.textContent.toLowerCase().indexOf(needle) >= 0;
                if (ok) { selects.forEach(function (sel) { var c = r.children[sel.dataset.idx]; if (sel.value !== '' && (!c || c.textContent.trim() !== sel.value)) { ok = false; } }); }
                r.style.display = ok ? '' : 'none'; if (ok) { shown++; }
            });
            count.textContent = shown + ' / ' + rows.length;
        }
        var sortIdx = -1, sortDir = 1;
        table.querySelectorAll('thead th').forEach(function (th, idx) {
            th.style.cursor = 'pointer';
            th.addEventListener('click', function () {
                sortDir = (sortIdx === idx) ? -sortDir : 1; sortIdx = idx;
                rows.sort(function (a, b) {
                    var x = a.children[idx] ? a.children[idx].textContent.trim() : '';
                    var y = b.children[idx] ? b.children[idx].textContent.trim() : '';
                    var nx = parseFloat(x), ny = parseFloat(y);
                    if (x !== '' && y !== '' && !isNaN(nx) && !isNaN(ny)) { return (nx - ny) * sortDir; }
                    return x.localeCompare(y) * sortDir;
                });
                rows.forEach(function (r) { tbody.appendChild(r); });
                apply();
            });
        });
        search.addEventListener('input', apply);
        selects.forEach(function (sel) { sel.addEventListener('change', apply); });
        apply();
    });
    </script>
</div>
