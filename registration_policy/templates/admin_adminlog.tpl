<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <p>{{$help_text}}</p>
    <form method="get" action="/registration_policy/adminlog" class="form-inline">
        <input type="text" class="form-control" name="q" value="{{$f_q}}" placeholder="{{$search_label}}" size="28">
        <select name="origin" class="form-control">
            <option value="">{{$origin_label}}: {{$all_label}}</option>
            <option value="manual" {{if $f_origin == 'manual'}}selected{{/if}}>manual</option>
            <option value="sync" {{if $f_origin == 'sync'}}selected{{/if}}>sync</option>
        </select>
        <button type="submit" class="btn btn-default">{{$filter_label}}</button>
    </form>
    <div class="table-responsive">
    <table class="table table-striped">
        <thead>
            <tr>
                <th><a href="{{$sort_origin_url}}">{{$origin_label}}{{$sort_origin_mark}}</a></th>
                <th>{{$actor_label}}</th>
                <th><a href="{{$sort_event_url}}">{{$event_label}}{{$sort_event_mark}}</a></th>
                <th>{{$detail_label}}</th>
                <th><a href="{{$sort_when_url}}">{{$when_label}}{{$sort_when_mark}}</a></th>
            </tr>
        </thead>
        <tbody>
            {{foreach $rows as $row}}
            <tr>
                <td>{{$row.origin}}</td>
                <td>{{$row.actor}}</td>
                <td>{{$row.event}}</td>
                <td>{{$row.detail}}</td>
                <td>{{$row.created_at}}</td>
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
