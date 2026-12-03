<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <div class="row">
        <div class="col-sm-6 col-md-3">
            <div class="panel panel-default">
                <div class="panel-heading">{{$default_label}}</div>
                <div class="panel-body"><span class="regpol-stat-value"><span class="label {{$default_class}}">{{$default}}</span></span></div>
            </div>
        </div>
        <div class="col-sm-6 col-md-3">
            <div class="panel panel-default">
                <div class="panel-heading">{{$cron_label}}</div>
                <div class="panel-body"><span class="regpol-stat-value">{{if $cron}}{{$yes}}{{else}}{{$no}}{{/if}}</span></div>
            </div>
        </div>
        <div class="col-sm-6 col-md-3">
            <div class="panel panel-default">
                <div class="panel-heading">{{$mx_label}}</div>
                <div class="panel-body"><span class="regpol-stat-value">{{if $mx_enabled}}{{$yes}}{{else}}{{$no}}{{/if}}</span></div>
            </div>
        </div>
        <div class="col-sm-6 col-md-3">
            <div class="panel panel-default">
                <div class="panel-heading">{{$last_compile_label}}</div>
                <div class="panel-body"><span class="regpol-stat-value">{{$last_compile}}</span></div>
            </div>
        </div>
    </div>
    <div class="panel panel-default">
        <div class="panel-heading">{{$compile_now_label}}</div>
        <div class="panel-body">
            <ul>
                <li>{{$local_count_label}}: {{$local_count}}</li>
                <li>{{$source_count_label}}: {{$source_count}}</li>
            </ul>
            <p><a class="btn btn-primary" href="/registration_policy/compiled">{{$compile_now_label}}</a></p>
        </div>
    </div>
    <div class="panel panel-default">
        <div class="panel-heading">{{$recent_label}}</div>
        <div class="panel-body">
            {{if $recent_rows}}
            <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr><th>{{$domain_label}}</th><th>{{$action_label}}</th><th>{{$source_label}}</th><th>{{$evaluated_label}}</th></tr>
                </thead>
                <tbody>
                    {{foreach $recent_rows as $row}}
                    <tr>
                        <td>{{$row.domain}}</td>
                        <td><span class="label {{$row.action_class}}">{{$row.action}}</span></td>
                        <td>{{$row.source}}</td>
                        <td>{{$row.evaluated_at}}</td>
                    </tr>
                    {{/foreach}}
                </tbody>
            </table>
            </div>
            {{else}}
            <p>{{$recent_empty}}</p>
            {{/if}}
        </div>
    </div>
</div>
