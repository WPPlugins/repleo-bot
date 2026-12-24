/* global repleoBotAdmin */
( function () {
	'use strict';

	function resultBox( button ) {
		if ( 'repleo_bot_test_ai' === button.getAttribute( 'data-action' ) ) {
			return document.getElementById( 'repleo-bot-ai-status' );
		}

		if ( 'repleo_bot_test_alert' === button.getAttribute( 'data-action' ) ) {
			return document.querySelector( '.repleo-bot-result[data-for="alert"]' );
		}

		var platform = button.getAttribute( 'data-platform' ) || 'secret';
		return document.querySelector( '.repleo-bot-result[data-for="' + platform + '"]' );
	}

	function setResult( box, message, isError ) {
		if ( ! box ) {
			return;
		}

		box.textContent = message;
		box.classList.remove( 'is-success', 'is-error', 'is-ok', 'is-bad' );

		if ( 'repleo-bot-ai-status' === box.id ) {
			box.classList.add( isError ? 'is-bad' : 'is-ok' );
			return;
		}

		box.classList.add( isError ? 'is-error' : 'is-success' );
	}

	// After a successful token test the same token drives the product sync,
	// so the catalogue is sent right away and the result shown under the field.
	function syncNow() {
		var box = document.getElementById( 'repleo-bot-ai-sync-status' );

		if ( ! box ) {
			return;
		}

		box.textContent = repleoBotAdmin.i18n.syncing;
		box.classList.remove( 'is-ok', 'is-bad' );

		var body = new FormData();
		body.append( 'action', 'repleo_bot_sync_now' );
		body.append( 'nonce', repleoBotAdmin.nonce );

		window.fetch( repleoBotAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				box.textContent = ( payload && payload.data && payload.data.message )
					? payload.data.message
					: repleoBotAdmin.i18n.failed;
				box.classList.add( payload && payload.success ? 'is-ok' : 'is-bad' );
			} )
			.catch( function () {
				box.textContent = repleoBotAdmin.i18n.failed;
				box.classList.add( 'is-bad' );
			} );
	}

	function run( button ) {
		var action = button.getAttribute( 'data-action' );
		var box    = resultBox( button );
		var label  = button.textContent;

		if ( button.getAttribute( 'data-confirm' ) && ! window.confirm( repleoBotAdmin.i18n.confirm ) ) {
			return;
		}

		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', repleoBotAdmin.nonce );

		if ( button.getAttribute( 'data-platform' ) ) {
			body.append( 'platform', button.getAttribute( 'data-platform' ) );
		}

		// The AI check reads the field as it is on screen, so an owner can
		// paste a token and verify it before saving.
		if ( 'repleo_bot_test_ai' === action ) {
			var tokenField = document.getElementById( 'ai_token' );
			body.append( 'token', tokenField ? tokenField.value : '' );
		}

		// Read both fields live, so an owner can try a chat id before saving.
		if ( 'repleo_bot_test_alert' === action ) {
			var chatField     = document.getElementById( 'admin_chat_id' );
			var platformField = document.getElementById( 'admin_platform' );

			body.append( 'chat_id', chatField ? chatField.value : '' );
			body.append( 'platform', platformField ? platformField.value : '' );
		}

		button.disabled    = true;
		button.textContent = repleoBotAdmin.i18n.working;
		setResult( box, '', false );

		window.fetch( repleoBotAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				var message = ( payload && payload.data && payload.data.message )
					? payload.data.message
					: repleoBotAdmin.i18n.failed;

				setResult( box, message, ! payload.success );

				if ( 'repleo_bot_test_ai' === action && payload.success && payload.data && payload.data.sync ) {
					syncNow();
				}

				if ( payload.success && payload.data && payload.data.urls ) {
					window.setTimeout( function () {
						window.location.reload();
					}, 1200 );
				}
			} )
			.catch( function () {
				setResult( box, repleoBotAdmin.i18n.failed, true );
			} )
			.then( function () {
				button.disabled    = false;
				button.textContent = label;
			} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var buttons = document.querySelectorAll( '.repleo-bot-action' );

		Array.prototype.forEach.call( buttons, function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				run( button );
			} );
		} );
	} );
}() );

/*
 * WhatsApp order updates tab: when a template is picked, build one row per
 * template variable right away (was printed inline before 4.2.1).
 */
( function () {
	function waTemplates() {
        var wrap = document.querySelector('.repleo-wrap[data-tpl]');
        if (!wrap) { return; }
        var TPL, VARS;
        try { TPL = JSON.parse(wrap.getAttribute('data-tpl')) || {}; } catch (e) { TPL = {}; }
        try { VARS = JSON.parse(wrap.getAttribute('data-vars')) || {}; } catch (e) { VARS = {}; }
        if (Array.isArray(TPL)) { TPL = {}; }
        var PICK = wrap.getAttribute('data-pick') || '';
        var NOVAR = wrap.getAttribute('data-novar') || '';

        function build(status, name, keep) {
            var box = document.querySelector('.repleo-wa-vars[data-status="' + status + '"]');
            if (!box) { return; }
            var info = TPL[name];
            var n = info ? info.n : 0;
            box.innerHTML = '';

            if (!n) {
                var em = document.createElement('em');
                em.className = 'description';
                em.textContent = NOVAR;
                box.appendChild(em);
            }
            for (var i = 0; i < n; i++) {
                var row = document.createElement('div');
                row.style.cssText = 'margin-bottom:6px;display:flex;align-items:center;gap:8px';
                var code = document.createElement('code');
                code.style.minWidth = '44px';
                code.textContent = '{{' + (i + 1) + '}}';
                var sel = document.createElement('select');
                sel.name = 'vars_' + status + '[' + i + ']';
                sel.style.minWidth = '190px';
                var o0 = document.createElement('option');
                o0.value = ''; o0.textContent = '— ' + PICK + ' —';
                sel.appendChild(o0);
                Object.keys(VARS).forEach(function (k) {
                    var o = document.createElement('option');
                    o.value = k; o.textContent = VARS[k];
                    if (keep && keep[i] === k) { o.selected = true; }
                    sel.appendChild(o);
                });
                row.appendChild(code); row.appendChild(sel);
                box.appendChild(row);
            }

            /* متن تمپلیت زیر ردیف‌ها، تا معلوم باشد هر جایگاه کجای جمله است */
            var body = box.parentNode.querySelector('.repleo-wa-body');
            if (!body) {
                body = document.createElement('p');
                body.className = 'description repleo-wa-body';
                body.style.marginTop = '8px';
                box.parentNode.appendChild(body);
            }
            body.textContent = info ? info.body : '';
        }

        document.querySelectorAll('select[name^="tpl_"]').forEach(function (sel) {
            var status = sel.name.replace(/^tpl_/, '');
            sel.addEventListener('change', function () {
                build(status, this.value, null);
                /* زبان تمپلیت انتخاب‌شده هم باید ذخیره شود */
                var hid = document.querySelector('input[name="lang_' + status + '"]');
                if (hid && TPL[this.value]) { hid.value = TPL[this.value].lang; }
            });
        });
    	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', waTemplates );
	} else {
		waTemplates();
	}
}() );

/*
 * Repleo AI notice: remember what the owner chose. The dismiss "×" counts as
 * "Stop showing this", so a dismissed notice never comes back.
 */
( function () {
	function send( notice, choice ) {
		var body = new FormData();

		body.append( 'action', 'repleo_bot_ai_notice' );
		body.append( 'nonce', notice.getAttribute( 'data-nonce' ) );
		body.append( 'choice', choice );

		window.fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var notice = event.target.closest( '.repleo-bot-ai-notice' );

		if ( ! notice ) {
			return;
		}

		if ( event.target.closest( '.notice-dismiss' ) ) {
			send( notice, 'never' );

			return;
		}

		var trigger = event.target.closest( '[data-repleo-bot-ai]' );

		if ( ! trigger ) {
			return;
		}

		var choice = trigger.getAttribute( 'data-repleo-bot-ai' );

		send( notice, choice );

		// "clicked" opens repleo.app in a new tab; leave this tab alone.
		if ( 'clicked' !== choice ) {
			notice.style.display = 'none';
		}
	} );
}() );

/* Buttons that ask before a heavy action (data-repleo-bot-confirm="question"). */
document.addEventListener( 'click', function ( e ) {
	var btn = e.target && e.target.closest ? e.target.closest( '[data-repleo-bot-confirm]' ) : null;
	if ( btn && ! window.confirm( btn.getAttribute( 'data-repleo-bot-confirm' ) ) ) {
		e.preventDefault();
	}
} );
