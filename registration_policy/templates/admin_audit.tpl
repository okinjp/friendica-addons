<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <p>
        <button type="button" id="regpol-aggregate-download" class="btn btn-default">{{$download_label}}</button>
    </p>
    <script>
    (function () {
        var btn = document.getElementById('regpol-aggregate-download');
        if (!btn) return;
        btn.addEventListener('click', function () {
            var csv = atob('{{$aggregate_csv_b64}}');
            var blob = new Blob([csv], {type: 'text/csv'});
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'registration_policy_aggregate.csv';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(a.href);
        });
    })();
    </script>
    <form method="get" action="/registration_policy/audit" class="form-inline">
        <input type="text" class="form-control" name="q" value="{{$f_q}}" placeholder="{{$search_label}}" size="28">
        <select name="action" class="form-control">
            <option value="">{{$action_label}}: {{$all_label}}</option>
            <option value="OPEN" {{if $f_action == 'OPEN'}}selected{{/if}}>OPEN</option>
            <option value="APPROVE" {{if $f_action == 'APPROVE'}}selected{{/if}}>APPROVE</option>
            <option value="REJECT" {{if $f_action == 'REJECT'}}selected{{/if}}>REJECT</option>
        </select>
        <select name="source" class="form-control">
            <option value="">{{$source_label}}: {{$all_label}}</option>
            <option value="local" {{if $f_source == 'local'}}selected{{/if}}>local</option>
            <option value="external" {{if $f_source == 'external'}}selected{{/if}}>external</option>
            <option value="mx" {{if $f_source == 'mx'}}selected{{/if}}>mx</option>
            <option value="default" {{if $f_source == 'default'}}selected{{/if}}>default</option>
        </select>
        <button type="submit" class="btn btn-default">{{$filter_label}}</button>
    </form>
    <div class="table-responsive">
    <table class="table table-striped">
        <thead>
            <tr>
                <th>{{$hash_label}}</th>
                <th><a href="{{$sort_domain_url}}">{{$domain_label}}{{$sort_domain_mark}}</a></th>
                <th><a href="{{$sort_action_url}}">{{$action_label}}{{$sort_action_mark}}</a></th>
                <th>{{$rule_label}}</th>
                <th><a href="{{$sort_source_url}}">{{$source_label}}{{$sort_source_mark}}</a></th>
                <th><a href="{{$sort_evaluated_url}}">{{$evaluated_label}}{{$sort_evaluated_mark}}</a></th>
            </tr>
        </thead>
        <tbody>
            {{foreach $rows as $row}}
            <tr>
                <td><code>{{$row.email_hash}}</code></td>
                <td>{{$row.domain}}</td>
                <td><span class="label {{$row.action_class}}">{{$row.action}}</span></td>
                <td>{{$row.matched_rule}}</td>
                <td>{{$row.source}}</td>
                <td>{{$row.evaluated_at}}</td>
            </tr>
            {{/foreach}}
        </tbody>
    </table>
    </div>
    <p class="regpol-pager">
        {{if $prev_url}}<a class="btn btn-default btn-sm" href="{{$prev_url}}">{{$prev_label}}</a> {{/if}}
        {{$pager_text}}
        {{if $next_url}} <a class="btn btn-default btn-sm" href="{{$next_url}}">{{$next_label}}</a>{{/if}}
    </p>
</div>
