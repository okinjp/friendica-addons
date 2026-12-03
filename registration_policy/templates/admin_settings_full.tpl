<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    {{$db_panel nofilter}}
    <form method="post" action="/registration_policy/settings">
        <input type="hidden" name="form_security_token" value="{{$form_security_token}}">
        {{include file="field_select.tpl" field=$default_field}}
        {{include file="field_select.tpl" field=$cron_field}}
        {{include file="field_select.tpl" field=$mx_field}}
        {{include file="field_input.tpl" field=$audit_days_field}}
        {{include file="field_input.tpl" field=$adminlog_days_field}}
        {{include file="field_input.tpl" field=$compiled_keep_field}}
        <button type="submit" name="regpol-submit" value="1" class="btn btn-primary">{{$save_label}}</button>
    </form>
</div>