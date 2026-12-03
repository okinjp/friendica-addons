<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <p>{{$hash_label}}: <code>{{$active_hash}}</code></p>
    <ul>
        <li>{{$local_label}}: {{$local_count}}</li>
        <li>{{$external_label}}: {{$external_count}}</li>
        <li>{{$mx_label}}: {{$mx_count}}</li>
    </ul>
    <p>{{$compiled_at_label}}: {{$compiled_at}}</p>
    <form method="post" action="/registration_policy/compiled">
        <input type="hidden" name="form_security_token" value="{{$form_security_token}}">
        <input type="hidden" name="regpol_compile_now" value="1">
        <button type="submit" name="regpol-submit" value="1" class="btn btn-primary">{{$compile_label}}</button>
    </form>
</div>