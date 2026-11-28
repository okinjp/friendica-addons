/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Thin UI for the custom_emojis management API.
 *
 * Loaded by templates/manage.tpl on /custom_emojis. All data comes from the
 * addon API (data-api attribute on #custom-emojis-app); the ACL lives in
 * the API, this file only renders what the API returns. State-changing
 * calls carry the X-Custom-Emojis header the API requires as a CSRF guard.
 */
(function () {
	'use strict';

	var app = document.getElementById('custom-emojis-app');
	if (!app) {
		return;
	}
	var api = app.getAttribute('data-api');
	var message = document.getElementById('custom-emojis-message');

	function say(text) {
		message.textContent = text;
	}

	function call(method, path, body) {
		var options = {method: method, credentials: 'same-origin', headers: {}};
		if (method !== 'GET') {
			options.headers['X-Custom-Emojis'] = '1';
		}
		if (body) {
			options.body = body;
		}
		return fetch(api + path, options).then(function (response) {
			return response.json().then(function (data) {
				if (!response.ok) {
					throw new Error(data.error || ('HTTP ' + response.status));
				}
				return data;
			});
		});
	}

	function esc(text) {
		// Escape for both text and double-quoted attribute contexts:
		// textContent->innerHTML alone leaves `"` untouched, which let a
		// stored URL break out of src="..." attributes (audit F-1).
		var div = document.createElement('div');
		div.textContent = text == null ? '' : String(text);
		return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	function refresh() {
		call('GET', '/emojis').then(function (data) {
			var tbody = document.querySelector('#custom-emojis-list tbody');
			tbody.innerHTML = '';
			var sorted = data.emojis.slice().sort(function (a, b) {
				var ca = a.category === '' ? '\uFFFF' : a.category;
				var cb = b.category === '' ? '\uFFFF' : b.category;
				if (ca !== cb) { return ca < cb ? -1 : 1; }
				return a.shortcode < b.shortcode ? -1 : 1;
			});
			var lastCategory = null;
			sorted.forEach(function (emoji) {
				if (emoji.category !== lastCategory) {
					lastCategory = emoji.category;
					var head = document.createElement('tr');
					head.innerHTML = '<td colspan="6" style="background:#f2f5f3"><strong>' +
						esc(lastCategory === '' ? '(no category)' : lastCategory) + '</strong></td>';
					tbody.appendChild(head);
				}
				var tr = document.createElement('tr');
				tr.innerHTML =
					'<td><img width="32" src="' + esc(emoji.url) + '" alt=""></td>' +
					'<td>:' + esc(emoji.shortcode) + ':</td>' +
					'<td>' + esc(emoji.category) + '</td>' +
					'<td>' + esc(emoji.license) + '</td>' +
					'<td>' + esc(emoji.note) + '</td>' +
					'<td></td>';

				var actions = tr.lastChild;

				var edit = document.createElement('button');
				edit.type = 'button';
				edit.textContent = 'Edit';
				edit.addEventListener('click', function () {
					editRow(emoji, tr);
				});
				actions.appendChild(edit);

				var replace = document.createElement('button');
				replace.type = 'button';
				replace.textContent = 'Replace image';
				replace.addEventListener('click', function () {
					replaceImage(emoji);
				});
				actions.appendChild(replace);

				var del = document.createElement('button');
				del.type = 'button';
				del.textContent = 'Delete';
				del.addEventListener('click', function () {
					if (window.confirm('Delete :' + emoji.shortcode + ': ? It will no longer be available in new posts.')) {
						call('DELETE', '/emojis/' + emoji.id)
							.then(function () { say('Deleted :' + emoji.shortcode + ':'); refresh(); })
							.catch(function (e) { say(e.message); });
					}
				});
				actions.appendChild(del);

				tbody.appendChild(tr);
			});
		}).catch(function (e) { say(e.message); });

		call('GET', '/ainori').then(function (data) {
			var box = document.getElementById('te-ainori');
			box.innerHTML = '';
			if (!data.ainori.length) {
				box.innerHTML = '<p>No ride-along reactions yet.</p>';
				return;
			}
			var table = document.createElement('table');
			table.className = 'table';
			table.innerHTML = '<thead><tr><th>Icon</th><th>Name</th><th>Home</th><th>Uses</th><th>Last used (UTC)</th><th>Becomes</th><th></th></tr></thead>';
			var tbody = document.createElement('tbody');
			data.ainori.forEach(function (entry) {
				var tr = document.createElement('tr');
				var action = '';
				if (entry.registered) {
					action = 'Registered';
				} else if (entry.error) {
					action = esc(entry.error);
				}
				tr.innerHTML =
					'<td><img width="32" src="' + esc(entry.url) + '" alt=""></td>' +
					'<td>' + esc(entry.name) + '</td>' +
					'<td>' + esc(entry.host) + '</td>' +
					'<td>' + esc(entry.uses) + '</td>' +
					'<td>' + esc(String(entry.last_used || '').slice(0, 10)) + '</td>' +
					'<td>:' + esc(entry.shortcode) + ':' +
						(!entry.registered && entry.category ? '<br>category: ' + esc(entry.category) : '') + '</td>' +
					'<td>' + action + '</td>';
				if (!entry.registered && !entry.error) {
					var button = document.createElement('button');
					button.type = 'button';
					button.textContent = 'Import';
					button.addEventListener('click', function () {
						button.disabled = true;
						call('POST', '/import_ainori', JSON.stringify({name: entry.name, host: entry.host}))
							.then(function (data) {
								say('Imported :' + entry.shortcode + ':' +
									(data.emoji && data.emoji.category ? ' (category: ' + data.emoji.category + ')' : ''));
								refresh();
							})
							.catch(function (e) { say(e.message); button.disabled = false; });
					});
					tr.lastChild.appendChild(button);
				}
				tbody.appendChild(tr);
			});
			table.appendChild(tbody);
			box.appendChild(table);
		}).catch(function () { /* ride-along list is best-effort */ });

		call('GET', '/log').then(function (data) {
			var tbody = document.querySelector('#custom-emojis-log tbody');
			tbody.innerHTML = '';
			data.log.forEach(function (entry) {
				var tr = document.createElement('tr');
				tr.innerHTML =
					'<td>' + esc(entry.created) + '</td>' +
					'<td>' + esc(entry.uid) + '</td>' +
					'<td>' + esc(entry.action) + '</td>' +
					'<td>:' + esc(entry.shortcode) + ':</td>' +
					'<td>' + esc(entry.detail) + '</td>';
				tbody.appendChild(tr);
			});
		}).catch(function () { /* log is best-effort */ });
	}

	function editRow(emoji, tr) {
		var cells = tr.children;
		[2, 3, 4].forEach(function (idx) {
			var value = cells[idx].textContent;
			cells[idx].innerHTML = '';
			var input = document.createElement('input');
			input.type = 'text';
			input.value = value;
			input.size = 20;
			cells[idx].appendChild(input);
		});
		var actions = tr.lastChild;
		actions.innerHTML = '';
		var save = document.createElement('button');
		save.type = 'button';
		save.textContent = 'Save';
		save.addEventListener('click', function () {
			var payload = {
				category: cells[2].firstChild.value,
				license: cells[3].firstChild.value,
				note: cells[4].firstChild.value
			};
			call('PUT', '/emojis/' + emoji.id, JSON.stringify(payload))
				.then(function () { say('Saved :' + emoji.shortcode + ':'); refresh(); })
				.catch(function (e) { say(e.message); });
		});
		actions.appendChild(save);
	}

	var fileInput = null;
	function replaceImage(emoji) {
		if (!fileInput) {
			fileInput = document.createElement('input');
			fileInput.type = 'file';
			fileInput.accept = 'image/png,image/gif,image/webp';
			fileInput.style.display = 'none';
			document.body.appendChild(fileInput);
		}
		fileInput.onchange = function () {
			if (!fileInput.files.length) {
				return;
			}
			var form = new FormData();
			form.append('image', fileInput.files[0]);
			call('POST', '/emojis/' + emoji.id + '/image', form)
				.then(function () { say('Image replaced for :' + emoji.shortcode + ':'); refresh(); })
				.catch(function (e) { say(e.message); });
			fileInput.value = '';
		};
		fileInput.click();
	}

	document.getElementById('custom-emojis-add').addEventListener('submit', function (event) {
		event.preventDefault();
		var form = new FormData(event.target);
		call('POST', '/emojis', form)
			.then(function (data) {
				say('Added :' + data.emoji.shortcode + ':');
				event.target.reset();
				refresh();
			})
			.catch(function (e) { say(e.message); });
	});

	var importForm = document.getElementById('custom-emojis-import');
	if (importForm) {
		importForm.addEventListener('submit', function (event) {
			event.preventDefault();
			var host = importForm.querySelector('input[name="host"]').value.trim();
			say('Importing categories from ' + host + ' …');
			call('POST', '/import_categories', JSON.stringify({host: host}))
				.then(function (data) {
					say('Categories from ' + data.host + ': ' + data.matched + ' matched, ' +
						data.updated.length + ' updated' +
						(data.updated.length ? ' (' + data.updated.join(', ') + ')' : '') + '.');
					refresh();
				})
				.catch(function (e) { say(e.message); });
		});
	}

	refresh();
})();
