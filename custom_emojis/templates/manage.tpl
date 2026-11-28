<div id="custom-emojis-app" data-api="{{$api}}">
	<h2>{{$title}}</h2>
	<p class="custom-emojis-warning">{{$warning}}</p>

	<h3>Add emoji</h3>
	<form id="custom-emojis-add" enctype="multipart/form-data">
		<p>
			<label>Shortcode (alphanumeric only, no underscores)<br>
			<input type="text" name="shortcode" required pattern="[A-Za-z0-9]+" maxlength="64" size="32"></label>
		</p>
		<p>
			<label>Category<br>
			<input type="text" name="category" maxlength="191" size="32"></label>
		</p>
		<p>
			<label>License / author note<br>
			<input type="text" name="license" maxlength="191" size="48"></label>
		</p>
		<p>
			<label>Note<br>
			<input type="text" name="note" maxlength="191" size="48"></label>
		</p>
		<p>
			<label>Image (png/gif/webp, max 1 MB)<br>
			<input type="file" name="image" accept="image/png,image/gif,image/webp" required></label>
		</p>
		<p><button type="submit">Add emoji</button></p>
	</form>
	<p id="custom-emojis-message" role="status"></p>

	<h3>Import categories from a Misskey-family server</h3>
	<form id="custom-emojis-import">
		<p>
			<label>Host (its /api/emojis categories are adopted for matching shortcodes)<br>
			<input type="text" name="host" required size="32" value="mi.okin-jp.net"></label>
			<button type="submit">Import categories</button>
		</p>
	</form>

	<h3>Import from ride-along reactions</h3>
<p>Custom emojis that users of this server recently reacted with (ride-along). Importing downloads the icon into this server's storage and registers it here; underscores are stripped from the name because they break federation naming.</p>
<div id="te-ainori"><p>Loading…</p></div>

<h3>Registered emojis</h3>
	<table class="table" id="custom-emojis-list">
		<thead>
			<tr><th>Icon</th><th>Shortcode</th><th>Category</th><th>License</th><th>Note</th><th>Actions</th></tr>
		</thead>
		<tbody></tbody>
	</table>

	<h3>Recent changes</h3>
	<table class="table" id="custom-emojis-log">
		<thead>
			<tr><th>Date (UTC)</th><th>User</th><th>Action</th><th>Emoji</th><th>Detail</th></tr>
		</thead>
		<tbody></tbody>
	</table>
</div>
<script src="{{$baseurl}}/addon/custom_emojis/custom_emojis.js?v=2.0.0"></script>
