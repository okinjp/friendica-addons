<h2>{{$title}}</h2>
<p><strong>{{$author}}</strong>{{if $plink}} · <a href="{{$plink}}">{{$back}}</a>{{/if}}</p>

{{if $status == 'ok'}}
<p><em>{{$msg_ok}}</em></p>
<h3>{{$trans_head}}</h3>
{{if $trans_title}}<p><strong>{{$trans_title}}</strong></p>{{/if}}
<div class="posttranslate-body">{{$trans_body nofilter}}</div>
<h3>{{$orig_head}}</h3>
{{if $orig_title}}<p><strong>{{$orig_title}}</strong></p>{{/if}}
<div class="posttranslate-original">{{$orig_body nofilter}}</div>
{{elseif $status == 'same_language'}}
<p>{{$msg_same}}</p>
{{elseif $status == 'empty'}}
<p>{{$msg_empty}}</p>
{{elseif $status == 'out_of_scope'}}
<p>{{$msg_scope}}</p>
{{elseif $status == 'not_configured'}}
<p>{{$msg_config}}</p>
{{elseif $status == 'retry_queued'}}
<p>{{$msg_queued}}</p>
{{else}}
<p>{{$msg_error}}</p>
{{/if}}
