<div id="custom-emojis-app" data-api="{{$api}}" data-i18n="{{$i18n}}">
	<h2>{{$title}}</h2>
	<p class="custom-emojis-warning">{{$warning}}</p>

	<h3>{{$t_add_emoji}}</h3>
	<form id="custom-emojis-add" enctype="multipart/form-data">
		<p>
			<label>{{$t_shortcode_hint}}<br>
			<input type="text" name="shortcode" required pattern="[A-Za-z0-9]+" maxlength="64" size="32"></label>
		</p>
		<p>
			<label>{{$t_category}}<br>
			<input type="text" name="category" maxlength="191" size="32"></label>
		</p>
		<p>
			<label>{{$t_license_author}}<br>
			<input type="text" name="license" maxlength="191" size="48"></label>
		</p>
		<p>
			<label>{{$t_note}}<br>
			<input type="text" name="note" maxlength="191" size="48"></label>
		</p>
		<p>
			<label>{{$t_image_hint}}<br>
			<input type="file" name="image" accept="image/png,image/gif,image/webp" required></label>
		</p>
		<p><button type="submit">{{$t_add_emoji}}</button></p>
	</form>
	<p id="custom-emojis-message" role="status"></p>

	<h3>{{$t_import_categories_title}}</h3>
	<form id="custom-emojis-import">
		<p>
			<label>{{$t_host_hint}}<br>
			<input type="text" name="host" required size="32" value="mi.okin-jp.net"></label>
			<button type="submit">{{$t_import_categories}}</button>
		</p>
	</form>

	<h3>{{$t_import_ainori_title}}</h3>
<p>{{$t_import_ainori_text}}</p>
<div id="te-ainori"><p>{{$t_loading}}</p></div>

<h3>{{$t_registered_emojis}}</h3>
	<table class="table" id="custom-emojis-list">
		<thead>
			<tr><th>{{$t_icon}}</th><th>{{$t_shortcode}}</th><th>{{$t_category}}</th><th>{{$t_license}}</th><th>{{$t_note}}</th><th>{{$t_actions}}</th></tr>
		</thead>
		<tbody></tbody>
	</table>

	<h3>{{$t_recent_changes}}</h3>
	<table class="table" id="custom-emojis-log">
		<thead>
			<tr><th>{{$t_date_utc}}</th><th>{{$t_user}}</th><th>{{$t_action}}</th><th>{{$t_emoji}}</th><th>{{$t_detail}}</th></tr>
		</thead>
		<tbody></tbody>
	</table>
</div>
<script src="{{$baseurl}}/addon/custom_emojis/custom_emojis.js?v=2.3.0"></script>
