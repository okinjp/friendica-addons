{{include file="field_input.tpl" field=$proxy_url}}
{{include file="field_select.tpl" field=$mode}}
{{include file="field_input.tpl" field=$animated_max_bytes}}
{{include file="field_checkbox.tpl" field=$include_sensitive}}
{{include file="field_checkbox.tpl" field=$public_only}}
<div class="submit"><input type="submit" name="mediaproxy-submit" value="{{$submit}}" /></div>
