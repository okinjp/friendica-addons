/* Post Translate: inline translation under frio posts.
 *
 * Adds a small "Translate" button under every post container
 * (.wall-item-container[data-uri-id]). Posts whose content language
 * (the lang attribute frio puts on .wall-item-content) already matches
 * the reader's target language get no button. Clicking the button
 * calls POST /posttranslate/api/translate and expands the result in
 * place under the post body; "Hide translation" removes it again.
 *
 * All post and translation text is inserted via textContent only.
 */
(function () {
	'use strict';

	var cfg = window.POSTTRANSLATE || null;
	if (!cfg || !cfg.base) {
		return;
	}
	var L = cfg.labels || {};

	var BTN_STYLE = 'background:none;border:1px solid #dfe5e1;border-radius:999px;'
		+ 'padding:2px 10px;font-size:13px;color:#66727a;cursor:pointer;line-height:1.5';
	var BLOCK_STYLE = 'margin:8px 0 4px;padding:10px 12px;background:#f7faf8;'
		+ 'border:1px solid #dfe5e1;border-radius:8px';
	var NOTE_STYLE = 'display:block;margin-top:8px;font-size:12px;color:#8a97a0';

	function primary(code) {
		return (code || '').toLowerCase().split('-')[0];
	}

	/* Language evidence.
	 *
	 * The lang mark frio renders comes from Friendica's language
	 * detector, which is unreliable on short text and on languages
	 * that share a script (observed in production: Japanese posts
	 * marked "en"/"ro"). Rendered content is unreliable too: it can
	 * carry a few stray characters of another script, so the rules
	 * below compare proportions, not raw counts.
	 * The button decision therefore combines the mark with script
	 * evidence counted from the visible text, and strong evidence
	 * wins over the mark.
	 *
	 * The rules below are the whole design: to cover another
	 * language later, add ONE evidence rule here (and, when the
	 * server side needs the same distrust, one mirror in
	 * posttranslate_item() in the PHP file). Current rules:
	 *
	 * - Hangul-dominant text is Korean, whatever the mark says.
	 * - Han-dominant text with several Chinese function characters
	 *   is Chinese, whatever the mark says — kana only counts
	 *   against this when it is a substantial share of the Han
	 *   count, because rendered content can carry a few stray kana
	 *   (and a vacuous kana >= latin with latin = 0 must not make
	 *   Chinese text "Japanese").
	 * - Kana-dominant text is Japanese, whatever the mark says.
	 */

	// Function characters common in Chinese, Simplified and
	// Traditional forms side by side in one set. None of them serves
	// as a function word in modern Japanese, so a few hits inside
	// kana-less Han text are strong evidence for Chinese.
	var ZH_MARKERS = '的了是这這们們么麼为為过過进進还還让讓给給对對与與吗嗎吧呢着著从從当當会會说說没沒个個他她它把被';
	var ZH_SET = {};
	ZH_MARKERS.split('').forEach(function (c) { ZH_SET[c] = true; });

	// Tokens that carry no language signal are removed before
	// counting: URLs, emoji shortcodes (:name: — they render as
	// literal latin text inside the content) and @mentions. A
	// Japanese post full of emoji shortcodes otherwise looks
	// latin-heavy and escapes the kana rule (observed in
	// production, 2026-12-02).
	function evidenceText(text) {
		return (text || '')
			.replace(/https?:\/\/\S+/g, ' ')
			.replace(/:[a-zA-Z0-9_+-]+:/g, ' ')
			.replace(/@\S+/g, ' ');
	}

	function scriptEvidence(text) {
		var ev = { kana: 0, latin: 0, han: 0, hangul: 0, zh: 0 };
		for (var i = 0; i < text.length; i++) {
			var code = text.charCodeAt(i);
			if (code >= 0x3040 && code <= 0x30FF) {
				ev.kana++;
			} else if (code >= 0xAC00 && code <= 0xD7AF) {
				ev.hangul++;
			} else if (code >= 0x4E00 && code <= 0x9FFF) {
				ev.han++;
				if (ZH_SET[text[i]]) {
					ev.zh++;
				}
			} else if ((code >= 0x41 && code <= 0x5A) || (code >= 0x61 && code <= 0x7A)) {
				ev.latin++;
			}
		}
		return ev;
	}

	// True when the post should be treated as already being in the
	// reader's language (and therefore gets no button).
	function isReaderLanguage(text, langMark) {
		var target = primary(cfg.target);
		var ev = scriptEvidence(evidenceText(text));

		// Strong script evidence beats the mark.
		if (ev.hangul >= 4 && target !== 'ko') {
			return false;
		}
		if (target === 'ja' && ev.han >= 8 && ev.zh >= 2 && ev.kana * 4 < ev.han) {
			// Chinese-looking: Han-dominant with Chinese function
			// characters, and kana — if any — is only noise next to
			// the Han count. (A strict kana === 0 test failed in
			// production: frio's rendered content for a Chinese post
			// contained 5 stray kana among 536 Han, which both broke
			// the Chinese rule and vacuously passed the kana rule
			// below because latin was 0.)
			return false;
		}

		if (langMark && primary(langMark) === target) {
			return true;
		}
		if (target === 'ja' && ev.kana > 0 && ev.kana >= ev.latin && ev.kana * 4 >= ev.han) {
			// Japanese: kana is a substantial share of the CJK text,
			// not a few stray characters.
			return true;
		}
		return false;
	}

	function api(uriId, check) {
		return fetch(cfg.base + '/posttranslate/api/translate', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-PostTranslate': '1'
			},
			body: JSON.stringify(check
				? { uri_id: Number(uriId), check: true }
				: { uri_id: Number(uriId) })
		}).then(function (r) {
			return r.json().then(function (data) { return { ok: r.ok, data: data }; });
		});
	}

	function translate(uriId, row, button) {
		button.disabled = true;
		button.textContent = L.working || 'Translating…';
		api(uriId, false).then(function (res) {
			var data = res.data || {};
			if (res.ok && data.status === 'ok') {
				showTranslation(row, data, button);
			} else if (data.status === 'retry_queued') {
				// A temporary failure: the server retries in the
				// background. Poll a few times for the result.
				enterWaiting(uriId, row, button);
			} else if (data.status === 'same_language' || data.status === 'empty'
				|| data.status === 'out_of_scope' || data.status === 'not_found') {
				// Nothing to offer for this post; drop the button quietly.
				row.remove();
			} else {
				button.disabled = false;
				button.textContent = '🌐 ' + (L.failed || 'Translation failed.');
			}
		}).catch(function () {
			button.disabled = false;
			button.textContent = '🌐 ' + (L.failed || 'Translation failed.');
		});
	}

	// While a background retry runs, the button stays clickable as a
	// manual "check now"; a few automatic checks are scheduled on top.
	var POLL_DELAYS = [30000, 60000, 120000];

	function enterWaiting(uriId, row, button) {
		button.disabled = false;
		button.dataset.ptCheck = '1';
		button.textContent = '🌐 ' + (L.queued || 'Retrying in the background…');
		schedulePoll(uriId, row, button, 0);
	}

	function schedulePoll(uriId, row, button, attempt) {
		if (attempt >= POLL_DELAYS.length) {
			// Polling is over; the button remains as a manual check.
			button.textContent = '🌐 ' + (L.check || 'Check the result');
			return;
		}
		button._ptTimer = setTimeout(function () {
			if (!document.contains(row)) { return; }
			checkOnce(uriId, row, button, true).then(function (done) {
				if (!done) {
					schedulePoll(uriId, row, button, attempt + 1);
				}
			});
		}, POLL_DELAYS[attempt]);
	}

	// Returns true when the waiting state is over (translation shown,
	// or the retry is gone for good).
	function checkOnce(uriId, row, button, automatic) {
		return api(uriId, true).then(function (res) {
			var data = res.data || {};
			if (res.ok && data.status === 'ok') {
				delete button.dataset.ptCheck;
				showTranslation(row, data, button);
				return true;
			}
			if (data.status === 'pending') {
				return false;
			}
			// 'failed': no result and no retry in flight.
			if (automatic) {
				delete button.dataset.ptCheck;
				button.disabled = false;
				button.textContent = '🌐 ' + (L.failed || 'Translation failed.');
				return true;
			}
			// A manual check that finds nothing starts a fresh attempt.
			delete button.dataset.ptCheck;
			translate(uriId, row, button);
			return true;
		}).catch(function () {
			// A failed probe says nothing about the retry; keep waiting
			// during automatic polling, and stay put on a manual click.
			return !automatic;
		});
	}

	function showTranslation(row, data, button) {
		var container = row.closest('.wall-item-container');
		var body = container ? container.querySelector('.wall-item-body') : null;

		var block = document.createElement('div');
		block.className = 'posttranslate-block';
		block.style.cssText = BLOCK_STYLE;
		block.setAttribute('dir', 'auto');

		if (data.title) {
			var t = document.createElement('p');
			var strong = document.createElement('strong');
			strong.textContent = data.title;
			t.appendChild(strong);
			block.appendChild(t);
		}

		String(data.body || '').split(/\n{2,}/).forEach(function (para) {
			para = para.trim();
			if (!para) { return; }
			var p = document.createElement('p');
			p.textContent = para;
			block.appendChild(p);
		});

		var note = document.createElement('span');
		note.style.cssText = NOTE_STYLE;
		note.textContent = (L.by || 'Translated by LibreTranslate')
			+ ' (' + (data.source || '?') + ' → ' + (data.target || cfg.target) + ') · ';
		var hide = document.createElement('a');
		hide.href = '#';
		hide.textContent = L.hide || 'Hide translation';
		hide.addEventListener('click', function (ev) {
			ev.preventDefault();
			block.remove();
			button.disabled = false;
			button.textContent = '🌐 ' + (L.translate || 'Translate');
			button.style.display = '';
		});
		note.appendChild(hide);
		block.appendChild(note);

		if (body && body.parentNode) {
			body.parentNode.insertBefore(block, body.nextSibling);
		} else {
			row.parentNode.insertBefore(block, row.nextSibling);
		}
		button.style.display = 'none';
	}

	function setupOne(el) {
		if (el.querySelector('.posttranslate-row')) {
			return;
		}
		var uriId = el.getAttribute('data-uri-id');
		if (!uriId) {
			return;
		}

		// Skip posts that are already in the reader's language. The
		// decision combines frio's lang mark with script evidence
		// from the text itself; see isReaderLanguage().
		var contentEl = el.querySelector('.wall-item-content');
		var lang = contentEl ? contentEl.getAttribute('lang') : null;
		var text = contentEl ? (contentEl.textContent || '') : '';
		if (isReaderLanguage(text, lang)) {
			return;
		}

		var row = document.createElement('div');
		row.className = 'posttranslate-row';
		row.style.cssText = 'margin:2px 0 4px';

		var button = document.createElement('button');
		button.type = 'button';
		button.style.cssText = BTN_STYLE;
		button.textContent = '🌐 ' + (L.translate || 'Translate');
		button.addEventListener('click', function () {
			if (button.dataset.ptCheck === '1') {
				if (button._ptTimer) {
					clearTimeout(button._ptTimer);
					button._ptTimer = null;
				}
				button.disabled = true;
				checkOnce(uriId, row, button, false).then(function () {
					if (button.dataset.ptCheck === '1') {
						button.disabled = false;
					}
				});
			} else {
				translate(uriId, row, button);
			}
		});
		row.appendChild(button);

		var like = el.querySelector('button[id^="like-"]');
		if (like && like.closest('div') && like.closest('div').parentNode) {
			var grp = like.closest('div');
			grp.parentNode.insertBefore(row, grp.nextSibling);
		} else {
			el.appendChild(row);
		}
	}

	function setup() {
		document.querySelectorAll('.wall-item-container[data-uri-id]').forEach(setupOne);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', setup);
	} else {
		setup();
	}

	// Live updates and infinite scroll bring in new posts.
	document.addEventListener('postprocess_liveupdate', setup);
	var pending = false;
	var observer = new MutationObserver(function () {
		if (pending) { return; }
		pending = true;
		setTimeout(function () { pending = false; setup(); }, 400);
	});
	observer.observe(document.body, { childList: true, subtree: true });
})();
