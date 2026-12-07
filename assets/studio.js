/* Panel Forge studio: a small single-page app on top of the panel-forge/v1 REST API. */
( function () {
	'use strict';

	var PF = window.PanelForge;
	var api = window.wp.apiFetch;
	api.use( api.createNonceMiddleware( PF.nonce ) );

	var app = document.getElementById( 'pf-app' );
	var state = {
		series: [], issues: [], current: null, issue: null, settings: null,
		busy: {}, // key -> label of running job
		proposal: null, // bible proposal from Claude
		openPrompt: {}, // uid -> { prompt, refs }
		notice: null,
		dirty: false,
	};

	/* ---------------- helpers ---------------- */

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function call( path, method, data ) {
		var opts = { url: PF.root + path, method: method || 'GET' };
		if ( data !== undefined ) {
			opts.data = data;
		}
		return api( opts );
	}
	function notice( msg, type ) {
		state.notice = { msg: msg, type: type || 'info' };
		render();
		if ( type !== 'error' ) {
			setTimeout( function () {
				if ( state.notice && state.notice.msg === msg ) {
					state.notice = null;
					render();
				}
			}, 6000 );
		}
	}
	function errMsg( e ) {
		return ( e && ( e.message || ( e.data && e.data.message ) ) ) || 'Something went wrong.';
	}
	/** Run a long job under a busy key, re-rendering before and after. */
	function job( key, label, fn ) {
		if ( state.busy[ key ] ) {
			return Promise.resolve();
		}
		state.busy[ key ] = label;
		render();
		return Promise.resolve()
			.then( fn )
			.catch( function ( e ) {
				if ( e && ( e.code === 'invalid_json' || e.code === 'fetch_error' ) ) {
					// Usually a web server or proxy time limit cut the connection. PHP keeps
					// running the job (ignore_user_abort), so reload the data in a minute.
					notice( 'The connection to the server timed out, but the job usually keeps running there. This screen will refresh in 60 seconds to pick up the result.', 'error' );
					setTimeout( function () {
						if ( ! state.dirty ) {
							load();
						}
					}, 60000 );
				} else {
					notice( errMsg( e ), 'error' );
				}
			} )
			.then( function () {
				delete state.busy[ key ];
				render();
			} );
	}
	function anyBusy() {
		return Object.keys( state.busy ).length > 0;
	}
	function route() {
		var h = location.hash.replace( /^#\/?/, '' ).split( '/' );
		return { view: h[ 0 ] || 'home', id: parseInt( h[ 1 ], 10 ) || 0 };
	}
	function go( hash ) {
		if ( state.dirty && ! window.confirm( 'You have unsaved changes. Leave without saving?' ) ) {
			return;
		}
		state.dirty = false;
		location.hash = hash;
	}
	/* Reference picker: upload new images or choose from the Media Library. */
	function openPicker( kind, i ) {
		state.picker = { kind: kind, i: i, items: [], page: 0, pages: 1, selected: {}, loading: false };
		return loadPickerPage();
	}
	function loadPickerPage() {
		var pk = state.picker;
		if ( ! pk || pk.loading || pk.page >= pk.pages ) {
			return Promise.resolve();
		}
		pk.loading = true;
		render();
		// With plain permalinks the REST root already has a query string (?rest_route=).
		var sep = PF.root.indexOf( '?' ) >= 0 ? '&' : '?';
		return call( '/media/library' + sep + 'page=' + ( pk.page + 1 ) ).then( function ( res ) {
			pk.items = pk.items.concat( res.items );
			pk.page = res.page;
			pk.pages = res.pages;
		} ).catch( function ( e ) {
			notice( errMsg( e ), 'error' );
		} ).then( function () {
			pk.loading = false;
			render();
		} );
	}
	function uploadFiles( files ) {
		var pk = state.picker;
		var list = Array.prototype.slice.call( files );
		return job( 'upload', 'Uploading ' + list.length + ' image' + ( list.length === 1 ? '' : 's' ), function () {
			var chain = Promise.resolve();
			list.forEach( function ( f ) {
				chain = chain.then( function () {
					var fd = new FormData();
					fd.append( 'file', f, f.name );
					return api( { url: PF.root + '/media/upload', method: 'POST', body: fd } ).then( function ( info ) {
						if ( pk ) {
							pk.items.unshift( info );
							pk.selected[ info.id ] = info;
						}
					} );
				} );
			} );
			return chain;
		} );
	}
	function renderPicker() {
		var pk = state.picker;
		var n = Object.keys( pk.selected ).length;
		var h = '<div class="pf-modal-back"><div class="pf-modal" role="dialog" aria-label="Choose reference images">' +
			'<div class="pf-modal-head"><h2>Choose reference images</h2>' + btn( 'picker-close', '×', 'title="Close"', 'button-link pf-modal-x' ) + '</div>' +
			( PF.canUpload ? '<p><label class="button button-primary pf-upload">Upload images<input type="file" accept="image/*" multiple data-upload="1"></label> <span class="pf-muted">or pick from your Media Library below.</span></p>' : '' ) +
			'<div class="pf-grid">';
		pk.items.forEach( function ( m ) {
			var on = !! pk.selected[ m.id ];
			h += '<button type="button" class="pf-pick' + ( on ? ' is-on' : '' ) + '" data-action="picker-toggle" data-id="' + m.id + '" title="' + esc( m.title ) + '"><img src="' + esc( m.thumb ) + '" alt="" loading="lazy"></button>';
		} );
		h += '</div>';
		if ( pk.loading ) {
			h += '<p><span class="spinner is-active"></span> Loading…</p>';
		} else if ( pk.page < pk.pages ) {
			h += '<p>' + btn( 'picker-more', 'Load more' ) + '</p>';
		} else if ( ! pk.items.length ) {
			h += '<p class="pf-muted">No images yet. Upload some.</p>';
		}
		h += '<div class="pf-modal-foot">' + btn( 'picker-add', n ? 'Add ' + n + ' image' + ( n === 1 ? '' : 's' ) : 'Add', n ? '' : 'disabled', 'button-primary' ) + ' ' + btn( 'picker-close', 'Cancel' ) + '</div></div></div>';
		return h;
	}
	function thumb( media, id ) {
		var m = media && media[ id ];
		return m ? m.thumb : '';
	}
	function full( media, id ) {
		var m = media && media[ id ];
		return m ? m.url : '';
	}
	function btn( action, label, attrs, cls ) {
		return '<button type="button" class="button ' + ( cls || '' ) + '" data-action="' + action + '" ' + ( attrs || '' ) + '>' + label + '</button>';
	}

	/* ---------------- loading ---------------- */

	function load() {
		var r = route();
		state.proposal = null;
		state.openPrompt = {};
		if ( r.view === 'settings' ) {
			return call( '/settings' ).then( function ( s ) {
				state.settings = s;
				render();
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		}
		if ( r.view === 'series' && r.id ) {
			return call( '/series/' + r.id ).then( function ( s ) {
				state.current = s;
				render();
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		}
		if ( r.view === 'issue' && r.id ) {
			return call( '/issues/' + r.id ).then( function ( i ) {
				state.issue = i;
				return call( '/series/' + i.series_id );
			} ).then( function ( s ) {
				state.current = s;
				render();
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		}
		return Promise.all( [ call( '/series' ), call( '/issues' ) ] ).then( function ( res ) {
			state.series = res[ 0 ];
			state.issues = res[ 1 ];
			render();
		} ).catch( function ( e ) {
			notice( errMsg( e ), 'error' );
		} );
	}

	/* ---------------- render ---------------- */

	function render() {
		var r = route();
		var html = '<header class="pf-top"><a class="pf-brand" href="#/" data-action="go-home">Panel Forge</a><nav>' +
			'<a href="#/" data-action="go-home"' + ( r.view !== 'settings' ? ' class="is-current"' : '' ) + '>Studio</a>' +
			( PF.canManage ? '<a href="#/settings"' + ( r.view === 'settings' ? ' class="is-current"' : '' ) + '>Settings</a>' : '' ) +
			'<a href="' + esc( PF.siteUrl ) + '">' + esc( PF.siteName || 'Site' ) + '</a>' +
			'<a href="' + esc( PF.logoutUrl ) + '">Log out</a></nav></header><main class="pf-main">';
		if ( state.notice ) {
			html += '<div class="notice notice-' + ( state.notice.type === 'error' ? 'error' : 'info' ) + ' pf-notice"><p>' + esc( state.notice.msg ) + '</p>' +
				btn( 'dismiss-notice', 'Dismiss', '', 'button-link' ) + '</div>';
		}
		var running = Object.keys( state.busy ).map( function ( k ) {
			return state.busy[ k ];
		} );
		if ( running.length ) {
			html += '<div class="pf-running"><span class="spinner is-active"></span> Working: ' + esc( running.join( ' · ' ) ) + '. Drawing a page can take a minute or two.</div>';
		}
		if ( r.view === 'settings' ) {
			html += PF.canManage ? renderSettings() : '<p>Only site administrators can change settings.</p>';
		} else if ( r.view === 'series' && state.current ) {
			html += renderSeries();
		} else if ( r.view === 'issue' && state.issue && state.current ) {
			html += renderIssue();
		} else {
			html += renderHome();
		}
		html += '</main>';
		if ( state.picker ) {
			html += renderPicker();
		}
		// Keep focus and scroll while re-rendering.
		var active = document.activeElement;
		var activeKey = active && active.getAttribute && active.getAttribute( 'data-bind' );
		var selStart = active && active.selectionStart;
		var scroll = window.scrollY;
		app.innerHTML = html;
		if ( activeKey ) {
			var el = app.querySelector( '[data-bind="' + activeKey.replace( /"/g, '\\"' ) + '"]' );
			if ( el ) {
				el.focus();
				try {
					el.setSelectionRange( selStart, selStart );
				} catch ( e ) {}
			}
		}
		window.scrollTo( 0, scroll );
	}

	function renderHome() {
		var h = '<h1 class="wp-heading-inline">Panel Forge</h1> ' + btn( 'new-series', 'New series', '', 'page-title-action' ) +
			btn( 'sample-series', 'Add The Otternauts (sample bible)', '', 'page-title-action' ) +
			'<p class="pf-intro">Keep each series bible here, let Claude write the issue and the page prompts, draw pages with Nano Banana using your reference art, review and redraw, then build the PDF.' +
			( PF.canManage ? ' First time? Add your Anthropic and Gemini API keys in <a href="#/settings">Settings</a>.' : '' ) + '</p>';
		if ( ! state.series.length ) {
			h += '<p>No series yet. Start a new one, or add the Otternauts bible as a starting point.</p>';
		}
		state.series.forEach( function ( s ) {
			var issues = state.issues.filter( function ( i ) {
				return i.series_id === s.id;
			} );
			h += '<div class="pf-card"><h2>' + esc( s.title ) + '</h2><p>' +
				btn( 'open-series', 'Bible and characters', 'data-id="' + s.id + '"', 'button-primary' ) + ' ' +
				btn( 'new-issue', 'New issue', 'data-id="' + s.id + '" data-next="' + ( issues.length + 1 ) + '"' ) + '</p>';
			if ( issues.length ) {
				h += '<ul class="pf-issues">';
				issues.forEach( function ( i ) {
					h += '<li><a href="#/issue/' + i.id + '">#' + esc( i.number ) + ' ' + esc( i.title ) + '</a> <span class="pf-muted">' + i.pages + ' pages</span></li>';
				} );
				h += '</ul>';
			}
			h += '</div>';
		} );
		return h;
	}

	/* ----- settings ----- */

	function renderSettings() {
		var s = state.settings;
		if ( ! s ) {
			return '<p>Loading…</p>';
		}
		function opt( list, val ) {
			return list.map( function ( o ) {
				return '<option value="' + esc( o ) + '"' + ( o === val ? ' selected' : '' ) + '>' + esc( o ) + '</option>';
			} ).join( '' );
		}
		return '<h1>Panel Forge settings</h1>' +
			'<form class="pf-settings" data-form="settings"><table class="form-table">' +
			'<tr><th>Anthropic API key</th><td><input type="password" name="anthropic_key" class="regular-text" autocomplete="off" placeholder="' + ( s.anthropic_key_set ? 'Saved (' + esc( s.anthropic_key_hint ) + '). Type to replace, or - to clear.' : 'sk-ant-…' ) + '"><p class="description">From console.anthropic.com → API keys. Stored in this site\'s database and only used by the server.</p></td></tr>' +
			'<tr><th>Claude model</th><td><input name="claude_model" class="regular-text" value="' + esc( s.claude_model ) + '"><p class="description">Default claude-opus-5-5.</p></td></tr>' +
			'<tr><th>Claude effort</th><td><select name="claude_effort">' + opt( [ 'low', 'medium', 'high', 'xhigh', 'max' ], s.claude_effort ) + '</select></td></tr>' +
			'<tr><th>Refusal fallback</th><td><label><input type="checkbox" name="claude_fallbacks" ' + ( s.claude_fallbacks ? 'checked' : '' ) + '> If a safety filter declines a request, let Anthropic retry it on a fallback model</label></td></tr>' +
			'<tr><th>Google Gemini API key</th><td><input type="password" name="gemini_key" class="regular-text" autocomplete="off" placeholder="' + ( s.gemini_key_set ? 'Saved (' + esc( s.gemini_key_hint ) + '). Type to replace, or - to clear.' : 'From aistudio.google.com' ) + '"><p class="description">From Google AI Studio → Get API key. Image models need a billing-enabled project.</p></td></tr>' +
			'<tr><th>Image model</th><td><select name="gemini_model_pick" data-bind="gemini_model_pick">' +
			opt( [ 'gemini-3-pro-image', 'gemini-nano-banana-2.1', 'gemini-3.1-flash-image', 'custom' ], [ 'gemini-3-pro-image', 'gemini-nano-banana-2.1', 'gemini-3.1-flash-image' ].indexOf( s.gemini_model ) >= 0 ? s.gemini_model : 'custom' ) +
			'</select> <input name="gemini_model" value="' + esc( s.gemini_model ) + '"><p class="description">gemini-3-pro-image is Nano Banana Pro (what Issue 1 used). gemini-nano-banana-2.1 is faster and cheaper.</p></td></tr>' +
			'<tr><th>Gemini endpoint</th><td><select name="gemini_endpoint">' + opt( [ 'interactions', 'generateContent' ], s.gemini_endpoint ) + '</select><p class="description">Interactions is Google\'s current API. Switch to generateContent only if Google support tells you to.</p></td></tr>' +
			'<tr><th>Default page size</th><td><select name="aspect_ratio">' + opt( PF.aspectRatios, s.aspect_ratio ) + '</select> <select name="image_size">' + opt( [ '1K', '2K', '4K' ], s.image_size ) + '</select><p class="description">2:3 portrait at 2K suits comic pages. 4K costs more.</p></td></tr>' +
			'<tr><th>Reference images per page</th><td><input type="number" min="0" max="14" name="max_refs" value="' + esc( s.max_refs ) + '"><p class="description">Character sheets, style art and the previous page are sent with each page, most important first. Gemini accepts up to 14.</p></td></tr>' +
			'<tr><th>Page address</th><td><code>' + esc( PF.siteUrl ) + '</code><input name="page_path" value="' + esc( s.page_path ) + '"><p class="description">Where this studio lives on your site. Default: forge.</p></td></tr>' +
			'<tr><th>Updates from GitHub</th><td><label><input type="checkbox" name="auto_update" ' + ( s.auto_update ? 'checked' : '' ) + '> Install new releases of Panel Forge automatically</label>' +
			'<p><input type="password" name="github_token" class="regular-text" autocomplete="off" placeholder="' + ( s.github_token_set ? 'Token saved (' + esc( s.github_token_hint ) + '). Type to replace, or - to clear.' : 'GitHub token (github_pat_…)' ) + '"></p>' +
			'<p class="description">The adamjyo/panel-forge repository is private, so WordPress needs a GitHub fine-grained token with read-only Contents access to that one repository. Version installed: ' + esc( PF.version ) + '.</p>' +
			'<p>' + btn( 'update-check', 'Check for updates now' ) + '</p></td></tr>' +
			'</table><p>' + btn( 'save-settings', 'Save settings', '', 'button-primary' ) + ' ' + btn( 'test-settings', 'Test connections' ) + '</p></form>';
	}

	/* ----- series ----- */

	function renderSeries() {
		var s = state.current;
		var kit = s.kit;
		var h = '<p><a href="#/" data-action="go-home">← All series</a></p>' +
			'<h1><input class="pf-title" data-bind="series.title" value="' + esc( s.title ) + '"></h1>' +
			'<p>' + btn( 'save-series', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled', 'button-primary' ) + '</p>';

		// Claude assistant.
		h += '<div class="pf-card"><h2>Ask Claude to update the bible</h2>' +
			'<p class="description">For example: "Add a new villain, a squid smuggler named Inkwell, with a prompt block", "Pip is a boy now", or after pasting a new bible: "Extract the prompt kit from this bible".</p>' +
			'<textarea rows="2" class="large-text" data-bind="assist" placeholder="What should change?"></textarea><p>' +
			btn( 'assist', 'Ask Claude', anyBusy() ? 'disabled' : '' ) + '</p>';
		if ( state.proposal ) {
			var p = state.proposal;
			h += '<div class="pf-proposal"><h3>Claude\'s proposal</h3><p>' + esc( p.change_summary ) + '</p>' +
				'<details><summary>Updated bible</summary><pre>' + esc( p.bible ) + '</pre></details>' +
				'<details><summary>Updated prompt kit (' + p.kit.characters.length + ' characters)</summary><pre>' + esc( kitText( p.kit ) ) + '</pre></details><p>' +
				btn( 'accept-proposal', 'Use this', '', 'button-primary' ) + ' ' + btn( 'discard-proposal', 'Discard' ) + '</p></div>';
		}
		h += '</div>';

		// Prompt kit.
		h += '<div class="pf-card"><h2>Prompt kit</h2><p class="description">These blocks are pasted word for word into every image prompt. Changing a few words here is the main reason characters drift, so edit with care.</p>' +
			'<h3>Style block</h3><textarea rows="6" class="large-text" data-bind="kit.style_block">' + esc( kit.style_block ) + '</textarea>' +
			'<h3>Style reference art</h3><p class="description">One or two approved finished pages or style references, sent with every page.</p>' +
			refStrip( kit.style_refs, s.media, 'style' ) +
			'<h3>Optional scene blocks</h3>';
		kit.extra_blocks.forEach( function ( b, i ) {
			h += '<div class="pf-row"><input data-bind="extra.' + i + '.name" value="' + esc( b.name ) + '"> ' + btn( 'remove-extra', 'Remove', 'data-i="' + i + '"', 'button-link-delete' ) +
				'<textarea rows="2" class="large-text" data-bind="extra.' + i + '.text">' + esc( b.text ) + '</textarea></div>';
		} );
		h += '<p>' + btn( 'add-extra', 'Add scene block' ) + '</p>' +
			'<h3>Scene line template</h3><textarea rows="2" class="large-text" data-bind="kit.scene_template">' + esc( kit.scene_template ) + '</textarea>' +
			'<h3>Avoid block</h3><textarea rows="3" class="large-text" data-bind="kit.avoid_block">' + esc( kit.avoid_block ) + '</textarea></div>';

		// Characters.
		h += '<div class="pf-card"><h2>Characters</h2><p class="description">Each character has a locked prompt block and approved reference art. The first image is the main reference sent with every page they appear on. "Draw model sheet" makes one with Nano Banana from the block.</p>';
		kit.characters.forEach( function ( c, i ) {
			var key = 'sheet-' + i;
			h += '<div class="pf-char"><div class="pf-row"><input class="pf-char-name" data-bind="char.' + i + '.name" value="' + esc( c.name ) + '"> ' +
				btn( 'model-sheet', state.busy[ key ] ? 'Drawing…' : 'Draw model sheet', 'data-i="' + i + '"' + ( state.busy[ key ] || state.dirty ? ' disabled title="Save first"' : '' ) ) + ' ' +
				btn( 'remove-char', 'Remove', 'data-i="' + i + '"', 'button-link-delete' ) + '</div>' +
				'<textarea rows="3" class="large-text" data-bind="char.' + i + '.block">' + esc( c.block ) + '</textarea>' +
				refStrip( c.refs, s.media, 'char', i ) + '</div>';
		} );
		h += '<p>' + btn( 'add-char', 'Add character' ) + '</p></div>';

		// Bible.
		h += '<div class="pf-card"><h2>Series bible</h2><p class="description">Markdown. Claude reads all of it for every script, rewrite and review.</p>' +
			'<textarea rows="30" class="large-text code" data-bind="series.bible">' + esc( s.bible ) + '</textarea></div>' +
			'<p>' + btn( 'save-series', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled', 'button-primary' ) + ' ' +
			btn( 'delete-series', 'Delete series', '', 'button-link-delete' ) + '</p>';
		return h;
	}

	function kitText( kit ) {
		var t = 'STYLE:\n' + kit.style_block + '\n\n';
		kit.extra_blocks.forEach( function ( b ) {
			t += b.name.toUpperCase() + ':\n' + b.text + '\n\n';
		} );
		t += 'SCENE TEMPLATE:\n' + kit.scene_template + '\n\nAVOID:\n' + kit.avoid_block + '\n\n';
		kit.characters.forEach( function ( c ) {
			t += c.name + ':\n' + c.block + '\n\n';
		} );
		return t;
	}

	function refStrip( ids, media, kind, i ) {
		var h = '<div class="pf-refs">';
		ids.forEach( function ( id, n ) {
			h += '<figure><a href="' + esc( full( media, id ) ) + '" target="_blank" rel="noopener"><img src="' + esc( thumb( media, id ) ) + '" alt=""></a>' +
				( n === 0 && kind === 'char' ? '<figcaption>main</figcaption>' : '' ) +
				'<button type="button" class="pf-x" data-action="remove-ref" data-kind="' + kind + '" data-i="' + ( i == null ? '' : i ) + '" data-id="' + id + '" title="Remove">×</button>' +
				( n > 0 ? '<button type="button" class="pf-first" data-action="first-ref" data-kind="' + kind + '" data-i="' + ( i == null ? '' : i ) + '" data-id="' + id + '" title="Make main reference">★</button>' : '' ) +
				'</figure>';
		} );
		h += '<button type="button" class="button pf-add-ref" data-action="add-ref" data-kind="' + kind + '" data-i="' + ( i == null ? '' : i ) + '">+ Add images</button></div>';
		return h;
	}

	/* ----- issue ----- */

	function renderIssue() {
		var is = state.issue;
		var kit = state.current.kit;
		var drawn = is.pages.filter( function ( p ) {
			return p.current;
		} ).length;
		function opt( list, val, labels ) {
			return list.map( function ( o, n ) {
				return '<option value="' + esc( o ) + '"' + ( o === val ? ' selected' : '' ) + '>' + esc( labels ? labels[ n ] : o ) + '</option>';
			} ).join( '' );
		}
		var h = '<p><a href="#/" data-action="go-home">← All series</a> · <a href="#/series/' + state.current.id + '">' + esc( state.current.title ) + ' bible</a></p>' +
			'<h1>#<input class="pf-num" type="number" data-bind="issue.number" value="' + esc( is.number ) + '"> <input class="pf-title" data-bind="issue.title" value="' + esc( is.title ) + '"></h1>';

		h += '<div class="pf-card"><h2>Story</h2>' +
			'<p class="description">Your synopsis, scenes and lines you want kept. Claude writes the cover and every page from this and the bible.</p>' +
			'<textarea rows="6" class="large-text" data-bind="issue.synopsis">' + esc( is.synopsis ) + '</textarea>' +
			( is.lesson ? '<p><strong>Lesson:</strong> ' + esc( is.lesson ) + '</p>' : '' ) +
			'<div class="pf-row pf-opts">' +
			'<label>Pages <input type="number" min="1" max="48" data-bind="plan.count" value="' + esc( state.planCount || 22 ) + '"></label>' +
			'<label>Page shape <select data-bind="issue.aspect_ratio">' + opt( PF.aspectRatios, is.aspect_ratio ) + '</select></label>' +
			'<label>Resolution <select data-bind="issue.image_size">' + opt( [ '1K', '2K', '4K' ], is.image_size ) + '</select></label>' +
			'<label>Lettering <select data-bind="issue.lettering">' + opt( [ 'in_image', 'blank_balloons', 'none' ], is.lettering, [ 'Drawn into the art', 'Empty balloons', 'No balloons' ] ) + '</select></label>' +
			'<label><input type="checkbox" data-bind="issue.continuity" ' + ( is.continuity ? 'checked' : '' ) + '> Send previous page as a reference</label>' +
			'</div>' +
			'<input class="large-text" data-bind="plan.notes" placeholder="Optional notes for this draft (e.g. more Pengui action, end on a cliffhanger)" value="' + esc( state.planNotes || '' ) + '">' +
			'<p>' + btn( 'plan', is.pages.length ? 'Rewrite the whole issue with Claude' : 'Write the issue with Claude', anyBusy() ? 'disabled' : '', 'button-primary' ) +
			( is.pages.length ? ' <span class="pf-muted">Pages without art are replaced; drawn pages are kept at the end.</span>' : '' ) + '</p></div>';

		// Toolbar.
		h += '<div class="pf-toolbar">' +
			btn( 'save-issue', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled', 'button-primary' ) + ' ' +
			btn( 'draw-missing', 'Draw pages without art', anyBusy() ? 'disabled' : '' ) + ' ' +
			btn( 'review-all', 'Review all unreviewed pages', anyBusy() ? 'disabled' : '' ) + ' ' +
			btn( 'build-pdf', 'Build PDF', anyBusy() || ! drawn ? 'disabled' : '' ) +
			' <label><input type="checkbox" data-bind="pdf.approved" ' + ( state.pdfApproved ? 'checked' : '' ) + '> approved pages only</label>' +
			( is.pdf && is.pdf.url ? ' <a class="button" href="' + esc( is.pdf.url ) + '" target="_blank" rel="noopener">Open PDF</a>' : '' ) +
			'<span class="pf-muted"> ' + drawn + ' of ' + is.pages.length + ' drawn</span></div>';

		is.pages.forEach( function ( p, n ) {
			h += renderPage( p, n, is, kit );
		} );
		h += '<p>' + btn( 'add-page', 'Add page' ) + ' ' + btn( 'add-cover', 'Add cover' ) + '</p>' +
			'<p>' + btn( 'delete-issue', 'Delete issue', '', 'button-link-delete' ) + '</p>';
		return h;
	}

	function renderPage( p, n, is, kit ) {
		var busy = state.busy[ 'page-' + p.uid ];
		var media = is.media || {};
		var review = p.review && p.review.for === p.current ? p.review : null;
		var h = '<div class="pf-page' + ( p.approved ? ' is-approved' : '' ) + ( busy ? ' is-busy' : '' ) + '" id="page-' + esc( p.uid ) + '">';
		h += '<div class="pf-page-art">';
		if ( p.current ) {
			h += '<a href="' + esc( full( media, p.current ) ) + '" target="_blank" rel="noopener"><img src="' + esc( full( media, p.current ) ) + '" alt=""></a>';
		} else {
			h += '<div class="pf-empty">No art yet</div>';
		}
		if ( p.versions.length > 1 ) {
			h += '<div class="pf-versions">';
			p.versions.forEach( function ( v, vi ) {
				h += '<button type="button" class="pf-ver' + ( v.id === p.current ? ' is-current' : '' ) + '" data-action="use-version" data-uid="' + esc( p.uid ) + '" data-id="' + v.id + '" title="' + esc( 'v' + ( vi + 1 ) + ' ' + v.at + ' ' + v.note ) + '"><img src="' + esc( thumb( media, v.id ) ) + '" alt="v' + ( vi + 1 ) + '"></button>';
			} );
			h += '</div>';
		}
		h += '</div><div class="pf-page-body">';
		h += '<div class="pf-row"><strong>' + ( n + 1 ) + '.</strong> <input class="pf-label" data-bind="page.' + esc( p.uid ) + '.label" value="' + esc( p.label ) + '"> ' +
			'<select data-bind="page.' + esc( p.uid ) + '.kind"><option value="page"' + ( p.kind === 'page' ? ' selected' : '' ) + '>Page</option><option value="cover"' + ( p.kind === 'cover' ? ' selected' : '' ) + '>Cover</option></select>' +
			'<span class="pf-spacer"></span>' +
			btn( 'move-up', '↑', 'data-uid="' + esc( p.uid ) + '" title="Move up"', 'button-small' ) +
			btn( 'move-down', '↓', 'data-uid="' + esc( p.uid ) + '" title="Move down"', 'button-small' ) +
			btn( 'delete-page', 'Delete', 'data-uid="' + esc( p.uid ) + '"', 'button-small button-link-delete' ) + '</div>';
		h += '<textarea rows="2" class="large-text" data-bind="page.' + esc( p.uid ) + '.summary" placeholder="What happens on this page">' + esc( p.summary ) + '</textarea>';

		// Characters and scene blocks.
		h += '<div class="pf-tags">';
		kit.characters.forEach( function ( c ) {
			var on = p.characters.some( function ( x ) {
				return x.toLowerCase() === c.name.toLowerCase();
			} );
			h += '<label class="pf-tag' + ( on ? ' is-on' : '' ) + '"><input type="checkbox" data-bind="pagechar.' + esc( p.uid ) + '" value="' + esc( c.name ) + '"' + ( on ? ' checked' : '' ) + '> ' + esc( c.name ) + '</label>';
		} );
		kit.extra_blocks.forEach( function ( b ) {
			var on = p.extras.indexOf( b.name ) >= 0;
			h += '<label class="pf-tag pf-tag-extra' + ( on ? ' is-on' : '' ) + '"><input type="checkbox" data-bind="pageextra.' + esc( p.uid ) + '" value="' + esc( b.name ) + '"' + ( on ? ' checked' : '' ) + '> ' + esc( b.name ) + '</label>';
		} );
		h += '</div>';
		var unknown = p.characters.filter( function ( x ) {
			return ! kit.characters.some( function ( c ) {
				return c.name.toLowerCase() === x.toLowerCase();
			} );
		} );
		if ( unknown.length ) {
			h += '<p class="pf-muted">Also on this page (not in the prompt kit, described in the script): ' + esc( unknown.join( ', ' ) ) + '</p>';
		}

		h += '<textarea rows="9" class="large-text code" data-bind="page.' + esc( p.uid ) + '.script" placeholder="Panel 1 (wide shot): …">' + esc( p.script ) + '</textarea>';

		// Prompt preview and override.
		var op = state.openPrompt[ p.uid ];
		h += '<details' + ( op || p.prompt_override ? ' open' : '' ) + '><summary data-action="show-prompt" data-uid="' + esc( p.uid ) + '">Full image prompt and references</summary>';
		if ( op ) {
			h += '<pre class="pf-prompt">' + esc( op.prompt ) + '</pre><div class="pf-refs">';
			op.refs.forEach( function ( r ) {
				h += '<figure><img src="' + esc( r.thumb ) + '" alt="" title="' + esc( r.title ) + '"></figure>';
			} );
			h += '</div>';
		}
		h += '<p class="description">To hand-write the whole prompt instead, put it here (leave empty to build it from the kit):</p>' +
			'<textarea rows="3" class="large-text code" data-bind="page.' + esc( p.uid ) + '.prompt_override">' + esc( p.prompt_override ) + '</textarea></details>';

		// Review.
		if ( review ) {
			h += '<div class="pf-review pf-review-' + esc( review.verdict ) + '"><strong>Claude\'s review: ' + esc( { approve: 'ready to use', edit: 'needs a small fix', redraw: 'needs a redraw' }[ review.verdict ] || review.verdict ) + '</strong>';
			if ( review.issues.length ) {
				h += '<ul>' + review.issues.map( function ( x ) {
					return '<li>' + esc( x ) + '</li>';
				} ).join( '' ) + '</ul>';
			}
			if ( review.edit_instruction ) {
				h += '<p>' + btn( 'apply-review-edit', 'Apply suggested fix with Nano Banana', 'data-uid="' + esc( p.uid ) + '"' + ( busy ? ' disabled' : '' ) ) + ' <span class="pf-muted">' + esc( review.edit_instruction ) + '</span></p>';
			}
			h += '</div>';
		}

		// Actions.
		h += '<div class="pf-actions">' +
			'<input class="regular-text" data-bind="instr.' + esc( p.uid ) + '" value="' + esc( ( state.instr && state.instr[ p.uid ] ) || '' ) + '" placeholder="Instruction (e.g. make Pip look scared; fix the misspelled caption)"> ' +
			btn( 'refine', 'Rewrite script with Claude', 'data-uid="' + esc( p.uid ) + '"' + ( busy ? ' disabled' : '' ) ) + ' ' +
			btn( 'edit-image', 'Edit image with Nano Banana', 'data-uid="' + esc( p.uid ) + '"' + ( busy || ! p.current ? ' disabled' : '' ) ) +
			'</div><div class="pf-actions">' +
			btn( 'draw', p.current ? 'Redraw' : 'Draw', 'data-uid="' + esc( p.uid ) + '"' + ( busy ? ' disabled' : '' ), 'button-primary' ) + ' ' +
			btn( 'review', 'Review with Claude', 'data-uid="' + esc( p.uid ) + '"' + ( busy || ! p.current ? ' disabled' : '' ) ) + ' ' +
			'<label><input type="checkbox" data-bind="approve.' + esc( p.uid ) + '"' + ( p.approved ? ' checked' : '' ) + ( p.current ? '' : ' disabled' ) + '> Approved for the book</label>' +
			( busy ? ' <span class="spinner is-active"></span> ' + esc( busy ) : '' ) +
			'</div>';
		h += '</div></div>';
		return h;
	}

	/* ---------------- data binding ---------------- */

	function findPage( uid ) {
		return state.issue.pages.filter( function ( p ) {
			return p.uid === uid;
		} )[ 0 ];
	}

	function onInput( e ) {
		var el = e.target;
		var bind = el.getAttribute( 'data-bind' );
		if ( ! bind ) {
			return;
		}
		var parts = bind.split( '.' );
		var val = el.type === 'checkbox' ? el.checked : el.value;
		var s = state.current;
		var rerender = el.tagName === 'SELECT' || el.type === 'checkbox';
		switch ( parts[ 0 ] ) {
			case 'gemini_model_pick':
				if ( val !== 'custom' ) {
					app.querySelector( '[name="gemini_model"]' ).value = val;
				}
				return;
			case 'assist':
				state.assist = val;
				return;
			case 'series':
				s[ parts[ 1 ] ] = val;
				break;
			case 'kit':
				s.kit[ parts[ 1 ] ] = val;
				break;
			case 'extra':
				s.kit.extra_blocks[ +parts[ 1 ] ][ parts[ 2 ] ] = val;
				break;
			case 'char':
				s.kit.characters[ +parts[ 1 ] ][ parts[ 2 ] ] = val;
				break;
			case 'issue':
				state.issue[ parts[ 1 ] ] = parts[ 1 ] === 'number' ? parseInt( val, 10 ) || 0 : ( parts[ 1 ] === 'continuity' ? ( val ? 1 : 0 ) : val );
				break;
			case 'plan':
				if ( parts[ 1 ] === 'count' ) {
					state.planCount = parseInt( val, 10 ) || 22;
				} else {
					state.planNotes = val;
				}
				return;
			case 'pdf':
				state.pdfApproved = val;
				return;
			case 'instr':
				state.instr = state.instr || {};
				state.instr[ parts[ 1 ] ] = val;
				return;
			case 'page':
				findPage( parts[ 1 ] )[ parts[ 2 ] ] = val;
				break;
			case 'pagechar':
			case 'pageextra':
				var pg = findPage( parts[ 1 ] );
				var listKey = parts[ 0 ] === 'pagechar' ? 'characters' : 'extras';
				var list = pg[ listKey ].filter( function ( x ) {
					return x.toLowerCase() !== el.value.toLowerCase();
				} );
				if ( el.checked ) {
					list.push( el.value );
				}
				pg[ listKey ] = list;
				break;
			case 'approve':
				findPage( parts[ 1 ] ).approved = val;
				break;
			default:
				return;
		}
		var wasDirty = state.dirty;
		state.dirty = true;
		if ( rerender || ! wasDirty ) {
			render();
		}
	}

	/* ---------------- saving and merging ---------------- */

	function saveSeries() {
		var s = state.current;
		return call( '/series/' + s.id, 'POST', { title: s.title, bible: s.bible, kit: s.kit } ).then( function ( res ) {
			state.current = res;
			state.dirty = false;
		} );
	}

	function issuePayload() {
		var is = state.issue;
		return {
			title: is.title, number: is.number, synopsis: is.synopsis, aspect_ratio: is.aspect_ratio,
			image_size: is.image_size, lettering: is.lettering, continuity: is.continuity,
			pages: is.pages.map( function ( p ) {
				return {
					uid: p.uid, label: p.label, kind: p.kind, summary: p.summary, script: p.script,
					characters: p.characters, extras: p.extras, prompt_override: p.prompt_override,
					approved: p.approved, current: p.current,
				};
			} ),
		};
	}

	function saveIssue() {
		return call( '/issues/' + state.issue.id, 'POST', issuePayload() ).then( function ( res ) {
			state.issue = res;
			state.dirty = false;
		} );
	}

	/** Save first when there are local edits, so a page job sees the latest script. */
	function saveIfDirty() {
		return state.dirty ? saveIssue() : Promise.resolve();
	}

	/**
	 * Merge a server issue after a page job. Generated fields come from the server for every page;
	 * the text of other pages stays local, because the user may have typed while the job ran.
	 */
	function mergeIssue( server, uid ) {
		var local = state.issue;
		var localByUid = {};
		local.pages.forEach( function ( p ) {
			localByUid[ p.uid ] = p;
		} );
		server.pages = server.pages.map( function ( sp ) {
			var lp = localByUid[ sp.uid ];
			if ( ! lp || sp.uid === uid || ! state.dirty ) {
				return sp;
			}
			[ 'label', 'kind', 'summary', 'script', 'characters', 'extras', 'prompt_override' ].forEach( function ( k ) {
				sp[ k ] = lp[ k ];
			} );
			return sp;
		} );
		if ( state.dirty ) {
			[ 'title', 'number', 'synopsis', 'aspect_ratio', 'image_size', 'lettering', 'continuity' ].forEach( function ( k ) {
				server[ k ] = local[ k ];
			} );
		}
		state.issue = server;
		if ( state.openPrompt[ uid ] ) {
			delete state.openPrompt[ uid ];
		}
	}

	function pageJob( uid, label, path, data ) {
		return job( 'page-' + uid, label, function () {
			return saveIfDirty().then( function () {
				return call( '/issues/' + state.issue.id + '/pages/' + uid + '/' + path, 'POST', data || {} );
			} ).then( function ( res ) {
				mergeIssue( res, uid );
			} );
		} );
	}

	function sequential( uids, label, path ) {
		var chain = Promise.resolve();
		var total = uids.length;
		uids.forEach( function ( uid, n ) {
			chain = chain.then( function () {
				return pageJob( uid, label + ' ' + ( n + 1 ) + ' of ' + total, path );
			} );
		} );
		return chain.then( function () {
			notice( 'Done: ' + label.toLowerCase() + ' ' + total + ' page' + ( total === 1 ? '' : 's' ) + '.' );
		} );
	}

	/* ---------------- actions ---------------- */

	var actions = {
		'dismiss-notice': function () {
			state.notice = null;
			render();
		},
		'go-home': function ( el, e ) {
			e.preventDefault();
			go( '#/' );
		},
		'save-settings': function () {
			var form = app.querySelector( '[data-form="settings"]' );
			var data = {};
			[ 'anthropic_key', 'github_token', 'page_path', 'claude_model', 'claude_effort', 'gemini_key', 'gemini_model', 'gemini_endpoint', 'aspect_ratio', 'image_size', 'max_refs' ].forEach( function ( k ) {
				data[ k ] = form.elements[ k ].value;
			} );
			data.claude_fallbacks = form.elements.claude_fallbacks.checked ? 1 : 0;
			data.auto_update = form.elements.auto_update.checked ? 1 : 0;
			return job( 'settings', 'Saving settings', function () {
				return call( '/settings', 'POST', data ).then( function ( s ) {
					state.settings = s;
					notice( 'Settings saved.' );
				} );
			} );
		},
		'update-check': function () {
			return job( 'update', 'Checking GitHub for a new version', function () {
				return call( '/settings/update-check', 'POST', {} ).then( function ( r ) {
					if ( r.error ) {
						return notice( 'Update check failed: ' + r.error, 'error' );
					}
					if ( r.available ) {
						notice( 'Version ' + r.latest + ' is available (you have ' + r.installed + '). ' + ( r.has_zip ? 'Install it from Dashboard → Updates, or wait for the automatic update.' : 'The release has no panel-forge.zip yet; the build may still be running.' ) );
					} else {
						notice( 'You have the latest version (' + r.installed + ').' );
					}
				} );
			} );
		},
		'test-settings': function () {
			return job( 'test', 'Testing Claude and Gemini', function () {
				return call( '/settings/test', 'POST', {} ).then( function ( r ) {
					var ok = r.claude === 'ok' && r.gemini === 'ok';
					notice( 'Claude: ' + r.claude + ' · Gemini: ' + r.gemini, ok ? 'info' : 'error' );
				} );
			} );
		},
		'new-series': function () {
			var title = window.prompt( 'Series title' );
			if ( ! title ) {
				return;
			}
			return call( '/series', 'POST', { title: title } ).then( function ( s ) {
				go( '#/series/' + s.id );
			} );
		},
		'sample-series': function () {
			return job( 'sample', 'Adding the Otternauts bible', function () {
				return call( '/series/sample', 'POST', {} ).then( function ( s ) {
					go( '#/series/' + s.id );
				} );
			} );
		},
		'open-series': function ( el ) {
			go( '#/series/' + el.getAttribute( 'data-id' ) );
		},
		'new-issue': function ( el ) {
			var title = window.prompt( 'Issue title', 'New issue' );
			if ( ! title ) {
				return;
			}
			return call( '/issues', 'POST', { series_id: +el.getAttribute( 'data-id' ), title: title, number: +el.getAttribute( 'data-next' ) } ).then( function ( i ) {
				go( '#/issue/' + i.id );
			} );
		},
		'save-series': function () {
			return job( 'save', 'Saving', function () {
				return saveSeries().then( function () {
					notice( 'Series saved.' );
				} );
			} );
		},
		'delete-series': function () {
			if ( ! window.confirm( 'Move this series to the trash? Its issues stay, and its images stay in the Media Library.' ) ) {
				return;
			}
			return call( '/series/' + state.current.id, 'DELETE' ).then( function () {
				state.dirty = false;
				go( '#/' );
			} );
		},
		assist: function () {
			var instruction = ( state.assist || '' ).trim();
			if ( ! instruction ) {
				return notice( 'Say what should change first.', 'error' );
			}
			return job( 'assist', 'Claude is updating the bible', function () {
				var first = state.dirty ? saveSeries() : Promise.resolve();
				return first.then( function () {
					return call( '/series/' + state.current.id + '/assist', 'POST', { instruction: instruction } );
				} ).then( function ( p ) {
					state.proposal = p;
				} );
			} );
		},
		'accept-proposal': function () {
			var p = state.proposal;
			state.current.bible = p.bible;
			state.current.kit = p.kit;
			state.proposal = null;
			state.assist = '';
			state.dirty = true;
			return actions[ 'save-series' ]();
		},
		'discard-proposal': function () {
			state.proposal = null;
			render();
		},
		'add-extra': function () {
			state.current.kit.extra_blocks.push( { name: 'New block', text: '' } );
			state.dirty = true;
			render();
		},
		'remove-extra': function ( el ) {
			state.current.kit.extra_blocks.splice( +el.getAttribute( 'data-i' ), 1 );
			state.dirty = true;
			render();
		},
		'add-char': function () {
			state.current.kit.characters.push( { name: 'NEW CHARACTER', block: 'NEW CHARACTER: ', refs: [] } );
			state.dirty = true;
			render();
		},
		'remove-char': function ( el ) {
			if ( ! window.confirm( 'Remove this character from the prompt kit?' ) ) {
				return;
			}
			state.current.kit.characters.splice( +el.getAttribute( 'data-i' ), 1 );
			state.dirty = true;
			render();
		},
		'add-ref': function ( el ) {
			var kind = el.getAttribute( 'data-kind' );
			var i = el.getAttribute( 'data-i' );
			return openPicker( kind, i );
		},
		'picker-close': function () {
			state.picker = null;
			render();
		},
		'picker-more': function () {
			return loadPickerPage();
		},
		'picker-toggle': function ( el ) {
			var pk = state.picker;
			var id = +el.getAttribute( 'data-id' );
			if ( pk.selected[ id ] ) {
				delete pk.selected[ id ];
			} else {
				pk.selected[ id ] = pk.items.filter( function ( m ) {
					return m.id === id;
				} )[ 0 ];
			}
			render();
		},
		'picker-add': function () {
			var pk = state.picker;
			var s = state.current;
			var list = pk.kind === 'style' ? s.kit.style_refs : s.kit.characters[ +pk.i ].refs;
			s.media = s.media || {};
			Object.keys( pk.selected ).forEach( function ( k ) {
				var a = pk.selected[ k ];
				if ( list.indexOf( a.id ) < 0 ) {
					list.push( a.id );
				}
				s.media[ a.id ] = a;
			} );
			state.picker = null;
			state.dirty = true;
			render();
		},
		'remove-ref': function ( el ) {
			var s = state.current;
			var id = +el.getAttribute( 'data-id' );
			var list = el.getAttribute( 'data-kind' ) === 'style' ? s.kit.style_refs : s.kit.characters[ +el.getAttribute( 'data-i' ) ].refs;
			list.splice( list.indexOf( id ), 1 );
			state.dirty = true;
			render();
		},
		'first-ref': function ( el ) {
			var s = state.current;
			var id = +el.getAttribute( 'data-id' );
			var list = el.getAttribute( 'data-kind' ) === 'style' ? s.kit.style_refs : s.kit.characters[ +el.getAttribute( 'data-i' ) ].refs;
			list.splice( list.indexOf( id ), 1 );
			list.unshift( id );
			state.dirty = true;
			render();
		},
		'model-sheet': function ( el ) {
			var i = +el.getAttribute( 'data-i' );
			var c = state.current.kit.characters[ i ];
			return job( 'sheet-' + i, 'Drawing a model sheet for ' + c.name, function () {
				return call( '/series/' + state.current.id + '/model-sheet', 'POST', { character: c.name } ).then( function ( r ) {
					var a = r.attachment;
					state.current.media[ a.id ] = a;
					c.refs.push( a.id );
					state.dirty = true;
					notice( 'Model sheet added to ' + c.name + '. Check it, click ★ to make it the main reference if it is right, then save.' );
				} );
			} );
		},

		/* issue */
		'save-issue': function () {
			return job( 'save', 'Saving', function () {
				return saveIssue().then( function () {
					notice( 'Issue saved.' );
				} );
			} );
		},
		'delete-issue': function () {
			if ( ! window.confirm( 'Move this issue to the trash? Its images stay in the Media Library.' ) ) {
				return;
			}
			return call( '/issues/' + state.issue.id, 'DELETE' ).then( function () {
				state.dirty = false;
				go( '#/' );
			} );
		},
		plan: function () {
			if ( state.issue.pages.length && ! window.confirm( 'Claude will rewrite every page. Pages without art are replaced; drawn pages are kept at the end. Continue?' ) ) {
				return;
			}
			return job( 'plan', 'Claude is writing the issue (a 22-page issue can take a few minutes)', function () {
				return saveIfDirty().then( function () {
					return call( '/issues/' + state.issue.id + '/plan', 'POST', { page_count: state.planCount || 22, notes: state.planNotes || '' } );
				} ).then( function ( res ) {
					state.issue = res;
					state.dirty = false;
					notice( 'Claude wrote ' + res.pages.length + ' pages. Read them over, then draw.' );
				} );
			} );
		},
		'add-page': function () {
			state.issue.pages.push( { uid: 'new-' + Date.now(), label: 'Page ' + ( state.issue.pages.length ), kind: 'page', summary: '', script: '', characters: [], extras: [], prompt_override: '', versions: [], current: 0, review: null, approved: false } );
			return saveIssue().then( render );
		},
		'add-cover': function () {
			state.issue.pages.unshift( { uid: 'new-' + Date.now(), label: 'Cover', kind: 'cover', summary: '', script: '', characters: [], extras: [], prompt_override: '', versions: [], current: 0, review: null, approved: false } );
			return saveIssue().then( render );
		},
		'delete-page': function ( el ) {
			if ( ! window.confirm( 'Delete this page? Its images stay in the Media Library.' ) ) {
				return;
			}
			var uid = el.getAttribute( 'data-uid' );
			state.issue.pages = state.issue.pages.filter( function ( p ) {
				return p.uid !== uid;
			} );
			state.dirty = true;
			render();
		},
		'move-up': function ( el ) {
			movePage( el.getAttribute( 'data-uid' ), -1 );
		},
		'move-down': function ( el ) {
			movePage( el.getAttribute( 'data-uid' ), 1 );
		},
		'use-version': function ( el ) {
			var p = findPage( el.getAttribute( 'data-uid' ) );
			p.current = +el.getAttribute( 'data-id' );
			p.approved = false;
			state.dirty = true;
			render();
		},
		'show-prompt': function ( el ) {
			var uid = el.getAttribute( 'data-uid' );
			if ( state.openPrompt[ uid ] ) {
				delete state.openPrompt[ uid ];
				return render();
			}
			return saveIfDirty().then( function () {
				return call( '/issues/' + state.issue.id + '/pages/' + uid + '/prompt' );
			} ).then( function ( r ) {
				state.openPrompt[ uid ] = r;
				render();
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		},
		refine: function ( el ) {
			var uid = el.getAttribute( 'data-uid' );
			var instruction = ( state.instr && state.instr[ uid ] ) || '';
			return pageJob( uid, 'Claude is rewriting the script', 'refine', { instruction: instruction } ).then( function () {
				if ( state.instr ) {
					state.instr[ uid ] = '';
				}
			} );
		},
		draw: function ( el ) {
			return pageJob( el.getAttribute( 'data-uid' ), 'Nano Banana is drawing', 'draw' );
		},
		'edit-image': function ( el ) {
			var uid = el.getAttribute( 'data-uid' );
			var instruction = ( ( state.instr && state.instr[ uid ] ) || '' ).trim();
			if ( ! instruction ) {
				return notice( 'Type what to change in the instruction box first.', 'error' );
			}
			return pageJob( uid, 'Nano Banana is editing', 'edit', { instruction: instruction } ).then( function () {
				state.instr[ uid ] = '';
			} );
		},
		'apply-review-edit': function ( el ) {
			var uid = el.getAttribute( 'data-uid' );
			return pageJob( uid, 'Nano Banana is applying the fix', 'edit', { instruction: findPage( uid ).review.edit_instruction } );
		},
		review: function ( el ) {
			return pageJob( el.getAttribute( 'data-uid' ), 'Claude is reviewing', 'review' );
		},
		'draw-missing': function () {
			var uids = state.issue.pages.filter( function ( p ) {
				return ! p.current;
			} ).map( function ( p ) {
				return p.uid;
			} );
			if ( ! uids.length ) {
				return notice( 'Every page already has art.' );
			}
			if ( ! window.confirm( 'Draw ' + uids.length + ' pages one after another? Keep this tab open. Each page is a paid Gemini image request.' ) ) {
				return;
			}
			return sequential( uids, 'Drawing page', 'draw' );
		},
		'review-all': function () {
			var uids = state.issue.pages.filter( function ( p ) {
				return p.current && ! ( p.review && p.review.for === p.current );
			} ).map( function ( p ) {
				return p.uid;
			} );
			if ( ! uids.length ) {
				return notice( 'Every drawn page already has a review.' );
			}
			return sequential( uids, 'Reviewing page', 'review' );
		},
		'build-pdf': function () {
			return job( 'pdf', 'Building the PDF', function () {
				return saveIfDirty().then( function () {
					return call( '/issues/' + state.issue.id + '/pdf', 'POST', { only_approved: state.pdfApproved ? 1 : 0 } );
				} ).then( function ( res ) {
					state.issue = res;
					notice( 'PDF ready. Use "Open PDF" to view or download it.' );
				} );
			} );
		},
	};

	function movePage( uid, dir ) {
		var pages = state.issue.pages;
		var i = pages.findIndex( function ( p ) {
			return p.uid === uid;
		} );
		var j = i + dir;
		if ( j < 0 || j >= pages.length ) {
			return;
		}
		var t = pages[ i ];
		pages[ i ] = pages[ j ];
		pages[ j ] = t;
		state.dirty = true;
		render();
	}

	/* ---------------- wiring ---------------- */

	app.addEventListener( 'click', function ( e ) {
		var el = e.target.closest( '[data-action]' );
		if ( ! el || el.disabled ) {
			return;
		}
		var fn = actions[ el.getAttribute( 'data-action' ) ];
		if ( fn ) {
			if ( el.tagName === 'SUMMARY' ) {
				e.preventDefault();
			}
			var r = fn( el, e );
			if ( r && r.catch ) {
				r.catch( function ( err ) {
					notice( errMsg( err ), 'error' );
				} );
			}
		}
	} );
	app.addEventListener( 'input', onInput );
	app.addEventListener( 'change', function ( e ) {
		if ( e.target.getAttribute && e.target.getAttribute( 'data-upload' ) ) {
			if ( e.target.files && e.target.files.length ) {
				uploadFiles( e.target.files );
			}
			return;
		}
		if ( e.target.tagName === 'SELECT' || e.target.type === 'checkbox' ) {
			onInput( e );
		}
	} );
	app.addEventListener( 'input', function ( e ) {
		// Selects and checkboxes are handled on change only.
		if ( e.target.tagName === 'SELECT' || e.target.type === 'checkbox' ) {
			e.stopImmediatePropagation();
		}
	}, true );
	window.addEventListener( 'hashchange', load );
	window.addEventListener( 'beforeunload', function ( e ) {
		if ( state.dirty || anyBusy() ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	load();
}() );
