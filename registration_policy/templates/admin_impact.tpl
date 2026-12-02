<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <p>{{$domain_count_label}}: {{$domain_count}}</p>
    <p class="regpol-ft-bar"></p>
    <div class="table-responsive">
    <table class="table table-striped regpol-ft">
        <thead>
            <tr><th>{{$domain_label}}</th><th>{{$transition_label}}</th><th>{{$old_label}}</th><th>{{$new_label}}</th></tr>
        </thead>
        <tbody>
            {{foreach $rows as $row}}
            <tr>
                <td>{{$row.domain}}</td>
                <td>{{$row.transition}}</td>
                <td>{{$row.old.action}} / {{$row.old.source}}</td>
                <td>{{$row.new.action}} / {{$row.new.source}}</td>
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
