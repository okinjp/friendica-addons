{{include file="field_input.tpl" field=$endpoint}}
{{include file="field_password.tpl" field=$api_key}}
<p>{{$key_state}}</p>
{{include file="field_input.tpl" field=$timeout}}
{{include file="field_input.tpl" field=$max_chars}}
{{include file="field_select.tpl" field=$scope}}
<div class="submit"><input type="submit" name="posttranslate-submit" value="{{$submit}}" /> <input type="submit" name="posttranslate-clear-cache" value="{{$clear}}" /></div>
