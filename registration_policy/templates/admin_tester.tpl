<div class="generic-page-wrapper">
    <h2>{{$title}}</h2>
    {{$nav_html nofilter}}
    <form method="get" action="/registration_policy/tester">
        {{include file="field_input.tpl" field=$email_field}}
        <button type="submit" class="btn btn-primary">{{$evaluate_label}}</button>
    </form>

    {{if $decision}}
    <h3>{{$result_label}}</h3>
    <dl>
        <dt>{{$email_label}}</dt><dd>{{$email}}</dd>
        <dt>{{$action_label}}</dt><dd><strong>{{$decision.action}}</strong></dd>
        <dt>{{$source_label}}</dt><dd>{{$decision.source}}</dd>
        {{if $decision.matched_rule}}<dt>{{$rule_label}}</dt><dd>{{$decision.matched_rule}}</dd>{{/if}}
        {{if $decision.description}}<dt>{{$description_label}}</dt><dd>{{$decision.description}}</dd>{{/if}}
        <dt>{{$mx_label}}</dt>
        <dd>
            {{if $mx}}
            <ul>{{foreach $mx as $host}}<li>{{$host}}</li>{{/foreach}}</ul>
            {{else}}{{$no}}{{/if}}
        </dd>
        <dt>{{$trace_label}}</dt>
        <dd>
            <ol>
                {{foreach $decision.trace as $step}}
                <li>{{$step.source}} / {{$step.match}} / {{$step.pattern}}</li>
                {{/foreach}}
            </ol>
        </dd>
    </dl>
    {{/if}}
</div>