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
	/** The bible entry a page tag points at: by permanent code, name or short name. */
	function entryFor( kit, tag ) {
		var t = String( tag || '' ).toLowerCase().trim();
		if ( ! t ) {
			return null;
		}
		var hit = null;
		kit.characters.forEach( function ( c ) {
			if ( ! hit && ( ( c.id && c.id === t ) || c.name.toLowerCase() === t ) ) {
				hit = c;
			}
		} );
		kit.characters.forEach( function ( c ) {
			( c.short || '' ).split( ',' ).forEach( function ( a ) {
				if ( ! hit && a.trim() && a.trim().toLowerCase() === t ) {
					hit = c;
				}
			} );
		} );
		return hit;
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

	function loadLists() {
		return Promise.all( [ call( '/series' ), call( '/issues' ) ] ).then( function ( res ) {
			state.series = res[ 0 ];
			state.issues = res[ 1 ];
		} );
	}

	function load() {
		var r = route();
		state.proposal = null;
		state.openPrompt = {};
		if ( r.view !== 'new-issue' ) {
			state.newIssue = null;
		}
		state.importer = null;
		if ( r.view === 'new-series' ) {
			state.kits = {};
			return loadLists().then( function () {
				return loadKits( 0 );
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		}
		loadLists().then( render ).catch( function () {} );
		if ( r.view === 'people' ) {
			return call( '/users' ).then( function ( res ) {
				state.people = res;
				render();
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		}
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
				state.current = markNames( s );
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
				state.current = markNames( s );
				render();
			} ).catch( function ( e ) {
				notice( errMsg( e ), 'error' );
			} );
		}
		return loadLists().then( render ).catch( function ( e ) {
			notice( errMsg( e ), 'error' );
		} );
	}

	/* ---------------- render ---------------- */

	function render() {
		var r = route();
		var html = '<header class="pf-top"><a class="pf-brand" href="#/" data-action="go-home">Panel Forge</a>' + issueMenu() + '<nav>' +
			'<a href="#/" data-action="go-home"' + ( r.view !== 'settings' && r.view !== 'people' ? ' class="is-current"' : '' ) + '>Studio</a>' +
			( PF.canMembers ? '<a href="#/people"' + ( r.view === 'people' ? ' class="is-current"' : '' ) + '>People</a>' : '' ) +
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
		if ( r.view === 'people' ) {
			html += PF.canMembers ? renderPeople() : '<p>Only Managers can see people.</p>';
		} else if ( r.view === 'settings' ) {
			html += PF.canManage ? renderSettings() : '<p>Only site administrators can change settings.</p>';
		} else if ( r.view === 'series' && state.current ) {
			html += renderSeries();
		} else if ( r.view === 'issue' && state.issue && state.current ) {
			html += renderIssue();
		} else if ( r.view === 'new-issue' ) {
			html += renderNewIssue();
		} else if ( r.view === 'new-series' ) {
			html += renderNewSeries();
		} else {
			html += renderHome();
		}
		html += '</main>';
		if ( state.picker ) {
			html += renderPicker();
		}
		if ( state.importer && r.view === 'series' && state.current ) {
			html += renderImporter();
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
		var h = '<div class="pf-hero"><h1 class="pf-hero-title">Your comic studio</h1><div>' + btn( 'new-series', '+ New series', '', 'page-title-action button-primary' ) +
			btn( 'sample-series', 'Add The Otternauts (bible and Issue 1)', '', 'page-title-action' ) + '</div></div>' +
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
				btn( 'new-issue', 'New issue', 'data-id="' + s.id + '" data-next="' + ( issues.length + 1 ) + '"' ) +
				( /otternauts/i.test( s.title ) && ! issues.some( function ( i ) {
					return i.number === 1;
				} ) ? ' ' + btn( 'sample-issue', 'Add Issue 1: The Fish Head Nebula', 'data-id="' + s.id + '"' ) : '' ) + '</p>';
			if ( issues.length ) {
				h += '<ul class="pf-issues">';
				issues.forEach( function ( i ) {
					h += '<li><a href="#/issue/' + i.id + '"><span class="pf-cover">' + ( i.cover ? '<img src="' + esc( i.cover ) + '" alt="" loading="lazy">' : '<span class="pf-cover-num">#' + esc( i.number ) + '</span>' ) + '</span>' +
						'<span class="pf-issue-name">#' + esc( i.number ) + ' ' + esc( i.title ) + '</span><span class="pf-muted pf-small">' + ( i.drawn || 0 ) + ' of ' + i.pages + ' pages drawn</span></a></li>';
				} );
				h += '</ul>';
			}
			h += '</div>';
		} );
		return h;
	}

	/* ----- people (modelled on the SongPress members tool) ----- */

	function renderPeople() {
		var pd = state.people;
		if ( ! pd ) {
			return '<p>Loading…</p>';
		}
		var f = state.newPerson || ( state.newPerson = { first: '', last: '', cls: 'creator', mode: 'link', password: '' } );
		var login = ( f.first.trim() + ( f.last.trim() ? '.' + f.last.trim() : '' ) ).toLowerCase().replace( /\s+/g, '' ).replace( /[^a-z0-9._@-]/g, '' );
		var h = '<h1>People</h1>';
		( state.invites || [] ).forEach( function ( inv, n ) {
			h += '<div class="pf-invite"><strong>' + esc( inv.name ) + '</strong>' + ( inv.note ? ' <span class="pf-muted">' + esc( inv.note ) + '</span>' : '' ) +
				'<textarea readonly rows="5" class="large-text code" data-invite="' + n + '">' + esc( inv.text ) + '</textarea><p>' +
				btn( 'copy-invite', 'Copy invitation', 'data-n="' + n + '"', 'button-primary' ) + ' ' + btn( 'dismiss-invite', 'Done', 'data-n="' + n + '"' ) +
				' <span class="pf-muted">Send it however you like (text, email, chat). ' + ( /Password: /.test( inv.text ) ? 'The password is shown only now; you can set a new one any time below.' : 'The link works once and runs out after 7 days.' ) + '</span></p></div>';
		} );
		h += '<p class="description">Panel Forge has its own classes, separate from WordPress roles. Nobody is emailed: you set a password or make a link, then send them the invitation yourself.</p><ul class="pf-classes">';
		pd.classes.forEach( function ( c ) {
			h += '<li><strong>' + esc( c.label ) + '</strong> ' + esc( c.about ) + '</li>';
		} );
		h += '</ul>';

		// Add.
		h += '<div class="pf-card"><h2>Add a person</h2><div class="pf-row pf-opts">' +
			'<label>First name <input data-bind="np.first" value="' + esc( f.first ) + '" autocomplete="off"></label>' +
			'<label>Last name <input data-bind="np.last" value="' + esc( f.last ) + '" autocomplete="off"></label>' +
			'<label>Class <select data-bind="np.cls">' + pd.classes.filter( function ( c ) {
				return c.assignable;
			} ).map( function ( c ) {
				return '<option value="' + c.key + '"' + ( c.key === f.cls ? ' selected' : '' ) + '>' + esc( c.label ) + '</option>';
			} ).join( '' ) + '</select></label></div>' +
			'<p class="description">Username: <strong>' + esc( login || 'firstname.lastname' ) + '</strong>. If that login already exists on this site (from SongPress, for example), it simply gets Forge access.</p>' +
			'<p><label><input type="radio" name="np-mode" data-bind="np.mode" value="link"' + ( f.mode === 'link' ? ' checked' : '' ) + '> Let them choose their own password (copy a link to send)</label><br>' +
			'<label><input type="radio" name="np-mode" data-bind="np.mode" value="password"' + ( f.mode === 'password' ? ' checked' : '' ) + '> Set a password now</label> ' +
			( f.mode === 'password' ? '<input data-bind="np.password" value="' + esc( f.password ) + '" placeholder="blank makes one; at least 8 characters" autocomplete="off" class="regular-text">' : '' ) + '</p>' +
			'<p>' + btn( 'create-person', 'Create login', anyBusy() ? 'disabled' : '', 'button-primary' ) + '</p></div>';

		// List.
		h += '<div class="pf-card"><h2>Everyone with access</h2><table class="pf-people"><thead><tr><th>Name</th><th>Username</th><th>Class</th><th>Last here</th><th></th></tr></thead><tbody>';
		pd.users.forEach( function ( u ) {
			var setting = state.pwFor === u.id;
			h += '<tr><td>' + esc( u.name ) + ( u.me ? ' <span class="pf-muted">(you)</span>' : '' ) + '</td><td><code>' + esc( u.login ) + '</code></td><td>';
			if ( u.wp_admin ) {
				h += 'Owner <span class="pf-muted">(WordPress admin)</span>';
			} else {
				h += '<select data-person-class="' + u.id + '">' + pd.classes.filter( function ( c ) {
					return c.assignable;
				} ).map( function ( c ) {
					return '<option value="' + c.key + '"' + ( c.key === u.class ? ' selected' : '' ) + '>' + esc( c.label ) + '</option>';
				} ).join( '' ) + '</select>';
			}
			h += '</td><td class="pf-muted">' + esc( u.last ? u.last.slice( 0, 16 ) : 'never' ) + '</td><td class="pf-people-actions">';
			if ( setting ) {
				h += '<input data-bind="pw.value" value="' + esc( state.pwValue || '' ) + '" placeholder="blank makes one" autocomplete="off"> ' +
					btn( 'save-password', 'Save', 'data-id="' + u.id + '"', 'button-primary button-small' ) + ' ' + btn( 'cancel-password', 'Cancel', '', 'button-small' );
			} else if ( ! u.wp_admin || PF.canManage ) {
				h += btn( 'set-password', 'Set password', 'data-id="' + u.id + '"', 'button-small' ) + ' ' +
					btn( 'make-link', 'Copy a set-password link', 'data-id="' + u.id + '"', 'button-small' ) +
					( u.wp_admin || u.me ? '' : ' ' + btn( 'remove-person', 'Remove access', 'data-id="' + u.id + '"', 'button-small button-link-delete' ) );
			}
			h += '</td></tr>';
		} );
		h += '</tbody></table></div>';
		return h;
	}

	function addInvite( name, text, note ) {
		state.invites = state.invites || [];
		state.invites.unshift( { name: name, text: text, note: note || '' } );
		window.scrollTo( 0, 0 );
	}

	function reloadPeople() {
		return call( '/users' ).then( function ( res ) {
			state.people = res;
		} );
	}

	/* ----- settings ----- */

	function renderVersions( u ) {
		u = u || {};
		var latest = u.error ? '<span class="pf-ver-num is-error">Couldn\'t check</span>' : ( u.latest ? '<span class="pf-ver-num">' + esc( u.latest ) + '</span>' : '<span class="pf-ver-num is-muted">Not checked yet</span>' );
		var h = '<div class="pf-versions">' +
			'<div class="pf-ver"><span class="pf-ver-label">You have</span><span class="pf-ver-num">' + esc( u.installed || PF.version ) + '</span></div>' +
			'<div class="pf-ver' + ( u.available ? ' is-new' : '' ) + '"><span class="pf-ver-label">Available</span>' + latest + '</div></div>';
		if ( u.error ) {
			h += '<p class="description">' + esc( u.error ) + '</p>';
		} else if ( u.available ) {
			h += '<p>' + btn( 'update-install', 'Update now to ' + u.latest, '', 'button-primary' ) + ' ' + btn( 'update-check', 'Check again' ) + '</p>' +
				( u.has_zip ? '' : '<p class="description">The release is still being built. Try again in a few minutes.</p>' ) +
				( u.url ? '<p class="description"><a href="' + esc( u.url ) + '" target="_blank" rel="noopener">What\'s new in ' + esc( u.latest ) + '</a></p>' : '' );
		} else if ( u.latest ) {
			h += '<p class="description">You\'re up to date.</p><p>' + btn( 'update-check', 'Check for updates now' ) + '</p>';
		} else {
			h += '<p>' + btn( 'update-check', 'Check for updates now' ) + '</p>';
		}
		return h;
	}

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
			'<tr><th>Version</th><td>' + renderVersions( s.update ) + '</td></tr>' +
			'<tr><th>Updates from GitHub</th><td><label><input type="checkbox" name="auto_update" ' + ( s.auto_update ? 'checked' : '' ) + '> Install new releases of Panel Forge automatically</label>' +
			'<p class="description">Updates come from the public GitHub releases of adamjyo/panel-forge. No token or account is needed.</p>' +
			'<details' + ( s.github_token_set ? ' open' : '' ) + '><summary>GitHub token (optional)</summary><p class="description">Only needed if the repository is ever made private again. Leave empty otherwise.</p>' +
			'<p><input type="password" name="github_token" class="regular-text" autocomplete="off" placeholder="' + ( s.github_token_set ? 'Token saved (' + esc( s.github_token_hint ) + '). Type to replace, or - to clear.' : 'GitHub token (github_pat_…)' ) + '"></p></details>' +
			'</td></tr>' +
			'</table><p>' + btn( 'save-settings', 'Save settings', '', 'button-primary' ) + ' ' + btn( 'test-settings', 'Test connections' ) + '</p></form>';
	}

	/* ----- series ----- */

	function renderSeries() {
		var s = state.current;
		var kit = s.kit;
		var h = '<p><a href="#/" data-action="go-home">← All series</a></p>' +
			'<h1><input class="pf-title" data-bind="series.title" value="' + esc( s.title ) + '"></h1>' +
			'<p>' + btn( 'save-series', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled', 'button-primary' ) + '</p>';

		// Quick list of every entry, to jump to it, plus add.
		h += '<div class="pf-card pf-jump"><strong>Characters, ships and creatures:</strong> ';
		kit.characters.forEach( function ( c, i ) {
			h += '<button type="button" class="pf-tag" data-action="jump" data-to="entry-' + i + '">' + esc( c.name || '(no name)' ) + '</button> ';
		} );
		h += btn( 'add-char', '+ Add character', '', 'button-small button-primary' ) + ' ' + btn( 'open-importer', 'Bring from another series', '', 'button-small' ) + ' <button type="button" class="pf-tag" data-action="jump" data-to="entry-style">Art style</button></div>';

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

		// Style entry.
		h += '<div class="pf-card" id="entry-style"><h2>Art style</h2><p class="description">The Style block is pasted word for word into every prompt (and into new issues\' session starter). Type an idea or load a sketch, make it into the prompt, then generate previews. Use a good preview as style reference art for the series.</p>' +
			entry( 'style', 0, {
				idea: kit.style_idea, sketch: kit.style_sketch, block: kit.style_block, previews: kit.style_previews, refs: kit.style_refs,
				blockBind: 'kit.style_block', ideaBind: 'style.idea', genLabel: 'Generate style preview',
			}, s.media ) +
			'<h3>Optional scene blocks</h3><p class="description">Added to a page\'s prompt when you tick them on that page (for example spacewalk gear).</p>';
		kit.extra_blocks.forEach( function ( b, i ) {
			h += '<div class="pf-row"><input data-bind="extra.' + i + '.name" value="' + esc( b.name ) + '"> ' + btn( 'remove-extra', 'Remove', 'data-i="' + i + '"', 'button-link-delete' ) +
				'<textarea rows="2" class="large-text" data-bind="extra.' + i + '.text">' + esc( b.text ) + '</textarea></div>';
		} );
		h += '<p>' + btn( 'add-extra', 'Add scene block' ) + '</p>' +
			'<details><summary>Scene line template and Avoid block</summary><h3>Scene line template</h3><textarea rows="2" class="large-text" data-bind="kit.scene_template">' + esc( kit.scene_template ) + '</textarea>' +
			'<h3>Avoid block</h3><textarea rows="3" class="large-text" data-bind="kit.avoid_block">' + esc( kit.avoid_block ) + '</textarea></details></div>';

		// Characters, ships, villains.
		h += '<div class="pf-card"><div class="pf-page-head"><h2>Characters, ships and creatures</h2><span class="pf-spacer"></span>' + btn( 'add-char', '+ Add character', '', 'button-primary' ) + ' ' + btn( 'save-series', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled' ) + '</div><p class="description">Each entry has a permanent 🔒 code that pages point to. Rename it, or change its short names, and on save the new name replaces the old one everywhere in this series: the bible, prompts, ideas, stories and starters. Each entry has an idea box, an optional sketch, and a locked prompt block that is pasted word for word wherever it appears. Generate previews (model sheets) with Nano Banana; "Use as reference" makes a preview part of the reference art sent with every page the entry is on.</p>';
		kit.characters.forEach( function ( c, i ) {
			h += '<div class="pf-entry" id="entry-' + i + '"><div class="pf-page-head"><label class="pf-name-label">Name <input class="pf-char-name" data-bind="char.' + i + '.name" value="' + esc( c.name ) + '" placeholder="Name, e.g. Captain Chowder"></label>' +
				'<label class="pf-short-label">Short names <input data-bind="char.' + i + '.short" value="' + esc( c.short || '' ) + '" placeholder="Nicknames, comma separated"></label>' +
				'<span class="pf-code" title="This entry\'s permanent code. Pages point to it, so renaming never leaves a page behind.">' + ( c.id ? '🔒 ' + esc( c.id ) : 'code given on save' ) + '</span><span class="pf-spacer"></span>' +
				btn( 'remove-char', 'Remove', 'data-i="' + i + '"', 'button-small button-link-delete' ) + '</div>' +
				entry( 'char', i, {
					idea: c.idea, sketch: c.sketch, block: c.block, previews: c.previews, refs: c.refs,
					blockBind: 'char.' + i + '.block', ideaBind: 'char.' + i + '.idea', genLabel: 'Generate preview',
				}, s.media ) + '</div>';
		} );
		h += '<p>' + btn( 'add-char', 'Add character, ship or creature' ) + '</p></div>';

		// Bible.
		h += '<div class="pf-card"><h2>Series bible</h2><p class="description">Markdown. Claude reads all of it for every script, rewrite and review.</p>' +
			'<textarea rows="30" class="large-text code" data-bind="series.bible">' + esc( s.bible ) + '</textarea></div>' +
			'<p>' + btn( 'save-series', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled', 'button-primary' ) + ' ' +
			btn( 'delete-series', 'Delete series', '', 'button-link-delete' ) + '</p>';
		return h;
	}

	/** One bible entry: preview + Generate on the left; idea, sketch, Make into prompt and prompt on the right. */
	function entry( target, i, e, media ) {
		var key = 'entry-' + target + i;
		var busy = state.busy[ key ];
		var latest = e.previews.length ? e.previews[ e.previews.length - 1 ] : ( e.refs[ 0 ] || 0 );
		var shown = state.entryShow && state.entryShow[ key ] ? state.entryShow[ key ] : latest;
		var d = 'data-target="' + target + '" data-i="' + i + '"';
		var h = '<div class="pf-page-grid"><div class="pf-page-art">';
		if ( shown ) {
			h += '<a href="' + esc( full( media, shown ) ) + '" target="_blank" rel="noopener"><img src="' + esc( full( media, shown ) ) + '" alt="Preview"></a>';
		} else {
			h += '<div class="pf-empty pf-empty-wide">' + ( busy ? '<span class="spinner is-active"></span> ' + esc( busy ) : 'No preview yet' ) + '</div>';
		}
		h += '<div class="pf-art-actions">' + btn( 'entry-preview', busy ? 'Working…' : e.genLabel, d + ( busy || ! ( e.block || '' ).trim() ? ' disabled' : '' ), 'button-primary' );
		if ( shown && e.refs.indexOf( shown ) < 0 ) {
			h += ' ' + btn( 'entry-use', 'Use as reference', d + ' data-id="' + shown + '"', 'button-small' );
		} else if ( shown ) {
			h += ' <span class="pf-badge">Reference</span>';
		}
		h += '</div>';
		if ( e.previews.length ) {
			h += '<div class="pf-versions">';
			e.previews.forEach( function ( id, n ) {
				h += '<button type="button" class="pf-ver' + ( id === shown ? ' is-current' : '' ) + '" data-action="entry-show" data-key="' + key + '" data-id="' + id + '" title="Preview ' + ( n + 1 ) + ( e.refs.indexOf( id ) >= 0 ? ' (reference)' : '' ) + '"><img src="' + esc( thumb( media, id ) ) + '" alt=""></button>';
			} );
			h += '</div>';
		}
		h += '<h3>Reference art</h3>' + refStrip( e.refs, media, target, target === 'char' ? i : null );
		h += '</div><div class="pf-page-body">' +
			'<label class="pf-box-label">Idea</label><textarea rows="3" class="large-text" data-bind="' + e.ideaBind + '" placeholder="Describe it in your own words: shape, colors, clothes, what makes it recognizable.">' + esc( e.idea ) + '</textarea>' +
			'<div class="pf-sketch-row">';
		if ( e.sketch ) {
			h += '<a href="' + esc( full( media, e.sketch ) ) + '" target="_blank" rel="noopener" class="pf-sketch"><img src="' + esc( thumb( media, e.sketch ) ) + '" alt="Sketch"></a>' +
				btn( 'entry-unsketch', 'Remove sketch', d, 'button-link-delete' ) + ' ';
		}
		h += fileBtn( e.sketch ? 'Replace sketch' : 'Load sketch', 'data-file="entry-sketch" ' + d, 'button-small' ) + ' ' +
			btn( 'entry-prompt', 'Make into prompt', d + ( busy ? ' disabled' : '' ) ) + '</div>' +
			'<label class="pf-box-label">Prompt</label><textarea rows="' + ( target === 'style' ? 7 : 4 ) + '" class="large-text code" data-bind="' + e.blockBind + '">' + esc( e.block ) + '</textarea>' +
			'</div></div>';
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

	function fileBtn( label, attrs, cls ) {
		return '<label class="button pf-upload ' + ( cls || '' ) + '">' + label + '<input type="file" accept="image/*" ' + attrs + '></label>';
	}

	function opt( list, val, labels ) {
		return list.map( function ( o, n ) {
			return '<option value="' + esc( o ) + '"' + ( String( o ) === String( val ) ? ' selected' : '' ) + '>' + esc( labels ? labels[ n ] : o ) + '</option>';
		} ).join( '' );
	}

	function issueMenu() {
		var r = route();
		var cur = r.view === 'issue' ? r.id : ( r.view === 'new-issue' ? 'new' : '' );
		var h = '<select class="pf-issue-menu" data-issue-menu="1" aria-label="Select issue"><option value="">Select issue…</option>';
		state.series.forEach( function ( s ) {
			var list = state.issues.filter( function ( i ) {
				return i.series_id === s.id;
			} );
			if ( ! list.length ) {
				return;
			}
			h += '<optgroup label="' + esc( s.title ) + '">';
			list.forEach( function ( i ) {
				h += '<option value="' + i.id + '"' + ( i.id === cur ? ' selected' : '' ) + '>#' + esc( i.number ) + ' ' + esc( i.title ) + '</option>';
			} );
			h += '</optgroup>';
		} );
		h += '<option value="new"' + ( cur === 'new' ? ' selected' : '' ) + '>+ New issue…</option></select>';
		return h;
	}

	/* ----- bringing characters across series ----- */

	function loadKits( exclude ) {
		state.kits = state.kits || {};
		var need = state.series.filter( function ( s ) {
			return s.id !== exclude && ! state.kits[ s.id ];
		} );
		return Promise.all( need.map( function ( s ) {
			return call( '/series/' + s.id ).then( function ( full ) {
				state.kits[ s.id ] = full;
			} );
		} ) ).then( render );
	}

	/** Checkbox list of every other series' characters. sel: { seriesId: { code: true } }. */
	function importList( exclude, sel ) {
		var others = state.series.filter( function ( s ) {
			return s.id !== exclude;
		} );
		if ( ! others.length ) {
			return '<p class="pf-muted">There are no other series to bring characters from yet.</p>';
		}
		var h = '';
		others.forEach( function ( s ) {
			var full = state.kits && state.kits[ s.id ];
			h += '<div class="pf-import-series"><strong>' + esc( s.title ) + '</strong> <span class="pf-muted pf-small">#' + s.id + '</span><div class="pf-tags">';
			if ( ! full ) {
				h += '<span class="spinner is-active"></span>';
			} else if ( ! full.kit.characters.length ) {
				h += '<span class="pf-muted">No characters.</span>';
			} else {
				full.kit.characters.forEach( function ( c ) {
					var on = sel[ s.id ] && sel[ s.id ][ c.id ];
					var img = c.refs[ 0 ] || c.previews[ c.previews.length - 1 ];
					h += '<label class="pf-tag pf-import-tag' + ( on ? ' is-on' : '' ) + '">' + ( img && full.media[ img ] ? '<img src="' + esc( full.media[ img ].thumb ) + '" alt="">' : '' ) +
						'<input type="checkbox" data-import="' + s.id + '" value="' + esc( c.id ) + '"' + ( on ? ' checked' : '' ) + '> ' + esc( c.name ) + '</label>';
				} );
			}
			h += '</div></div>';
		} );
		return h;
	}

	function importPayload( sel ) {
		return Object.keys( sel ).map( function ( sid ) {
			return { from: +sid, ids: Object.keys( sel[ sid ] ).filter( function ( k ) {
				return sel[ sid ][ k ];
			} ) };
		} ).filter( function ( x ) {
			return x.ids.length;
		} );
	}

	function renderNewSeries() {
		var f = state.newSeries = state.newSeries || { title: '', sel: {} };
		return '<h1>New series</h1><div class="pf-card">' +
			'<p><input class="large-text pf-title" data-bind="ns.title" placeholder="Series title" value="' + esc( f.title ) + '"></p>' +
			'<h3>Bring characters from another series (optional)</h3><p class="description">Each one is copied with its prompt, short names, sketch, previews and reference art, and gets its own new 🔒 code here, so changing it in one series won\'t change the other.</p>' +
			importList( 0, f.sel ) +
			'<p>' + btn( 'create-series', 'Create series', anyBusy() ? 'disabled' : '', 'button-primary' ) + '</p></div>';
	}

	function renderImporter() {
		return '<div class="pf-modal-back"><div class="pf-modal" role="dialog" aria-label="Bring characters from another series">' +
			'<div class="pf-modal-head"><h2>Bring characters from another series</h2>' + btn( 'importer-close', '×', 'title="Close"', 'button-link pf-modal-x' ) + '</div>' +
			'<p class="description">Copies come with their prompt, short names, sketch, previews and reference art, and get their own new 🔒 code in this series. Names already here are skipped.</p>' +
			importList( state.current.id, state.importer.sel ) +
			'<div class="pf-modal-foot">' + btn( 'importer-go', 'Bring them in', importPayload( state.importer.sel ).length ? '' : 'disabled', 'button-primary' ) + ' ' + btn( 'importer-close', 'Cancel' ) + '</div></div></div>';
	}

	function renderNewIssue() {
		var f = state.newIssue;
		if ( ! f ) {
			var sid = state.series.length ? state.series[ 0 ].id : 0;
			var pre = parseInt( ( location.hash.split( '/' )[ 2 ] || '' ), 10 );
			if ( pre ) {
				sid = pre;
			}
			f = state.newIssue = { series_id: sid, title: '', plot: '', pages: 22, story: true };
		}
		var nums = state.issues.filter( function ( i ) {
			return i.series_id === +f.series_id;
		} ).map( function ( i ) {
			return i.number;
		} );
		f.number = f.number || ( nums.length ? Math.max.apply( null, nums ) + 1 : 1 );
		if ( ! state.series.length ) {
			return '<h1>New issue</h1><p>Start a series first: ' + btn( 'new-series', 'New series' ) + ' ' + btn( 'sample-series', 'Add The Otternauts (bible and Issue 1)' ) + '</p>';
		}
		return '<h1>New issue</h1><div class="pf-card">' +
			'<div class="pf-row pf-opts"><label>Series <select data-bind="ni.series_id">' + opt( state.series.map( function ( s ) {
				return s.id;
			} ), f.series_id, state.series.map( function ( s ) {
				return s.title;
			} ) ) + '</select></label>' +
			'<label>Number <input type="number" class="pf-num-sm" data-bind="ni.number" value="' + esc( f.number ) + '"></label>' +
			'<label>Pages <input type="number" min="1" max="48" class="pf-num-sm" data-bind="ni.pages" value="' + esc( f.pages ) + '"></label></div>' +
			'<p><input class="large-text" data-bind="ni.title" placeholder="Working title (Claude can suggest one)" value="' + esc( f.title ) + '"></p>' +
			'<h3>Plotting</h3><p class="description">Type your ideas for the issue: the scenes, jokes, lines and the lesson you want. Claude turns them into a full story and an idea for every page.</p>' +
			'<textarea rows="8" class="large-text" data-bind="ni.plot" placeholder="The crew finds a planet made of cheese…">' + esc( f.plot ) + '</textarea>' +
			'<p><label><input type="checkbox" data-bind="ni.story"' + ( f.story ? ' checked' : '' ) + '> Write the full story with Claude right away</label></p>' +
			'<p class="description">The new issue is built the same way as the series\' last issue: its session starter prompt goes with every page, followed by the page prompt.</p>' +
			'<p>' + btn( 'create-issue', 'Create issue', anyBusy() ? 'disabled' : '', 'button-primary' ) + '</p></div>';
	}

	function renderIssue() {
		var is = state.issue;
		var kit = state.current.kit;
		var drawn = is.pages.filter( function ( p ) {
			return p.current;
		} ).length;
		var h = '<p><a href="#/series/' + state.current.id + '">' + esc( state.current.title ) + ' bible and characters</a></p>' +
			'<h1>#<input class="pf-num" type="number" data-bind="issue.number" value="' + esc( is.number ) + '"> <input class="pf-title" data-bind="issue.title" value="' + esc( is.title ) + '"></h1>';

		// 1. Plotting -> full story.
		h += '<div class="pf-card"><h2>Plotting</h2>' +
			'<p class="description">Type ideas for this issue. Claude writes the full story from them, then puts an idea for every page in the page idea boxes below (pages that already have art keep theirs).</p>' +
			'<textarea rows="6" class="large-text" data-bind="issue.plot" placeholder="Ideas, scenes, lines you want, the lesson…">' + esc( is.plot ) + '</textarea>' +
			'<div class="pf-row pf-opts"><label>Story pages <input type="number" min="1" max="48" class="pf-num-sm" data-bind="plan.count" value="' + esc( state.planCount || Math.max( 1, is.pages.filter( function ( p ) {
				return p.kind === 'page';
			} ).length ) || 22 ) + '"></label> ' +
			btn( 'story', is.synopsis ? 'Rewrite the full story with Claude' : 'Write the full story with Claude', anyBusy() ? 'disabled' : '', 'button-primary' ) + '</div>' +
			'<h3>Full story</h3><textarea rows="' + ( is.synopsis ? 10 : 3 ) + '" class="large-text" data-bind="issue.synopsis" placeholder="The story, beginning to end. Write it yourself or let Claude write it from the plotting notes.">' + esc( is.synopsis ) + '</textarea>' +
			'<p><label>Lesson <input class="regular-text" data-bind="issue.lesson" value="' + esc( is.lesson ) + '"></label></p></div>';

		// 2. How prompts are built.
		h += '<div class="pf-card"><details' + ( state.openStarter ? ' open' : '' ) + '><summary data-action="toggle-starter"><strong>How this issue is drawn</strong> <span class="pf-muted">' +
			( is.prompt_mode === 'starter' ? 'session starter prompt + page prompt' : 'prompt kit blocks + page prompt' ) + ', ' + esc( is.aspect_ratio ) + ', ' + esc( is.image_size ) + '</span></summary>' +
			( is.notes ? '<div class="pf-notes">' + esc( is.notes ).replace( /\n/g, '<br>' ) + '</div>' : '' ) +
			'<div class="pf-row pf-opts">' +
			'<label>Prompts <select data-bind="issue.prompt_mode">' + opt( [ 'starter', 'kit' ], is.prompt_mode, [ 'Session starter + page prompt (Issue 1 method)', 'Prompt kit blocks + page prompt' ] ) + '</select></label>' +
			'<label>Page shape <select data-bind="issue.aspect_ratio">' + opt( PF.aspectRatios, is.aspect_ratio ) + '</select></label>' +
			'<label>Resolution <select data-bind="issue.image_size">' + opt( [ '1K', '2K', '4K' ], is.image_size ) + '</select></label>' +
			'<label>Lettering <select data-bind="issue.lettering">' + opt( [ 'in_image', 'blank_balloons', 'none' ], is.lettering, [ 'Drawn into the art (option A)', 'Empty balloons (option B)', 'No balloons' ] ) + '</select></label>' +
			'<label><input type="checkbox" data-bind="issue.continuity" ' + ( is.continuity ? 'checked' : '' ) + '> Send previous page as a reference</label></div>';
		if ( is.prompt_mode === 'starter' ) {
			h += '<h3>Session starter prompt</h3><p class="description">Sent to Nano Banana before every page prompt, like pasting it at the start of a Gemini chat. The lettering option you did not pick and the "Reply Ready" line are left out automatically.</p>' +
				'<textarea rows="12" class="large-text code" data-bind="issue.starter">' + esc( is.starter ) + '</textarea>' +
				'<p>' + btn( 'starter-default', 'Rebuild from the bible\'s prompt kit' ) + '</p>';
		}
		h += '<h3>Notes</h3><textarea rows="3" class="large-text" data-bind="issue.notes">' + esc( is.notes ) + '</textarea></details></div>';

		// Toolbar.
		h += '<div class="pf-toolbar">' +
			btn( 'save-issue', state.dirty ? 'Save changes' : 'Saved', state.dirty ? '' : 'disabled', 'button-primary' ) + ' ' +
			btn( 'plan', 'Make all prompts with Claude', anyBusy() ? 'disabled' : '' ) + ' ' +
			btn( 'draw-missing', 'Generate pages without art', anyBusy() ? 'disabled' : '' ) + ' ' +
			btn( 'review-all', 'Review unreviewed pages', anyBusy() ? 'disabled' : '' ) + ' ' +
			fileBtn( 'Add art from files', 'multiple data-file="bulk-art"' ) + ' ' +
			btn( 'build-pdf', 'Build PDF', anyBusy() || ! drawn ? 'disabled' : '' ) +
			' <label><input type="checkbox" data-bind="pdf.approved" ' + ( state.pdfApproved ? 'checked' : '' ) + '> approved only</label>' +
			( is.pdf && is.pdf.url ? ' <a class="button" href="' + esc( is.pdf.url ) + '" target="_blank" rel="noopener">Open PDF</a>' : '' ) +
			'<span class="pf-muted"> ' + drawn + ' of ' + is.pages.length + ' drawn</span></div>';

		if ( ! is.pages.length ) {
			h += '<p class="pf-muted">No pages yet. Write the full story above, or add pages by hand.</p>';
		}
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
		var u = esc( p.uid );
		var review = p.review && p.review.for === p.current ? p.review : null;
		var curVer = p.versions.filter( function ( v ) {
			return v.id === p.current;
		} )[ 0 ];
		var h = '<section class="pf-page' + ( p.approved ? ' is-approved' : '' ) + ( busy ? ' is-busy' : '' ) + '" id="page-' + u + '">';

		// Heading.
		h += '<div class="pf-page-head"><h2><input class="pf-label" data-bind="page.' + u + '.label" value="' + esc( p.label ) + '" placeholder="' + ( p.kind === 'cover' ? 'Cover' : 'Page ' + n ) + '"></h2>' +
			'<select data-bind="page.' + u + '.kind"><option value="page"' + ( p.kind === 'page' ? ' selected' : '' ) + '>Page</option><option value="cover"' + ( p.kind === 'cover' ? ' selected' : '' ) + '>Cover</option></select>' +
			'<span class="pf-spacer"></span>' +
			( p.approved ? '<span class="pf-badge">Approved</span>' : '' ) +
			btn( 'move-up', '↑', 'data-uid="' + u + '" title="Move up"', 'button-small' ) +
			btn( 'move-down', '↓', 'data-uid="' + u + '" title="Move down"', 'button-small' ) +
			btn( 'delete-page', 'Delete', 'data-uid="' + u + '"', 'button-small button-link-delete' ) + '</div>';

		h += '<div class="pf-page-grid"><div class="pf-page-art">';
		// Left: preview + Generate.
		if ( p.current ) {
			h += '<a href="' + esc( full( media, p.current ) ) + '" target="_blank" rel="noopener"><img src="' + esc( full( media, p.current ) ) + '" alt="' + esc( p.label ) + '"></a>';
		} else {
			h += '<div class="pf-empty">' + ( busy ? '<span class="spinner is-active"></span> ' + esc( busy ) : 'No art yet' ) + '</div>';
		}
		h += '<div class="pf-art-actions">' +
			btn( 'draw', p.current ? 'Generate again' : 'Generate', 'data-uid="' + u + '"' + ( busy || ! ( p.script || '' ).trim() && ! p.prompt_override ? ' disabled title="Write or make the prompt first"' : '' ), 'button-primary' ) + ' ' +
			fileBtn( 'Upload art', 'data-file="page-art" data-uid="' + u + '"', 'button-small' ) +
			'</div>';
		if ( p.versions.length > 1 ) {
			h += '<div class="pf-versions">';
			p.versions.forEach( function ( v, vi ) {
				h += '<button type="button" class="pf-ver' + ( v.id === p.current ? ' is-current' : '' ) + '" data-action="use-version" data-uid="' + u + '" data-id="' + v.id + '" title="' + esc( 'v' + ( vi + 1 ) + ' ' + v.at + ' ' + v.note ) + '"><img src="' + esc( thumb( media, v.id ) ) + '" alt="v' + ( vi + 1 ) + '"></button>';
			} );
			h += '</div>';
		}
		if ( p.current ) {
			h += '<div class="pf-art-actions">' + btn( 'review', 'Review with Claude', 'data-uid="' + u + '"' + ( busy ? ' disabled' : '' ), 'button-small' ) +
				' <label><input type="checkbox" data-bind="approve.' + u + '"' + ( p.approved ? ' checked' : '' ) + '> Approved for the book</label></div>';
			if ( curVer && curVer.note ) {
				h += '<p class="pf-muted pf-small">' + esc( curVer.note ) + ( curVer.at ? ' · ' + esc( curVer.at ) : '' ) + '</p>';
			}
		}
		h += '</div><div class="pf-page-body">';

		// Right: idea box, sketch, Make into prompt, prompt box.
		h += '<label class="pf-box-label" for="idea-' + u + '">Idea</label>' +
			'<textarea id="idea-' + u + '" rows="4" class="large-text" data-bind="page.' + u + '.summary" placeholder="What happens on this page, in your own words. Lines in quotes are kept word for word.">' + esc( p.summary ) + '</textarea>';
		h += '<div class="pf-sketch-row">';
		if ( p.sketch ) {
			h += '<a href="' + esc( full( media, p.sketch ) ) + '" target="_blank" rel="noopener" class="pf-sketch"><img src="' + esc( thumb( media, p.sketch ) ) + '" alt="Sketch"></a>' +
				'<span class="pf-muted pf-small">Your sketch: Claude follows it when making the prompt, and Nano Banana uses it as the layout.</span> ' +
				btn( 'remove-sketch', 'Remove sketch', 'data-uid="' + u + '"', 'button-link-delete' ) + ' ';
		}
		h += fileBtn( p.sketch ? 'Replace sketch' : 'Load sketch', 'data-file="page-sketch" data-uid="' + u + '"', 'button-small' ) + ' ' +
			btn( 'idea', 'Make into prompt', 'data-uid="' + u + '"' + ( busy ? ' disabled' : '' ) ) + '</div>';
		h += '<label class="pf-box-label" for="prompt-' + u + '">Prompt</label>' +
			'<textarea id="prompt-' + u + '" rows="10" class="large-text code" data-bind="page.' + u + '.script" placeholder="' + ( p.kind === 'cover' ? 'The cover prompt' : 'Page ' + n + '. Four panels: …\nPanel 1 (wide): …\nChowder: &quot;…&quot;' ) + '">' + esc( p.script ) + '</textarea>';

		// Characters and scene blocks.
		h += '<div class="pf-tags">';
		kit.characters.forEach( function ( c ) {
			var on = p.characters.some( function ( x ) {
				return entryFor( kit, x ) === c;
			} );
			h += '<label class="pf-tag' + ( on ? ' is-on' : '' ) + '" title="Code ' + esc( c.id ) + '"><input type="checkbox" data-bind="pagechar.' + u + '" value="' + esc( c.id || c.name ) + '"' + ( on ? ' checked' : '' ) + '> ' + esc( c.name ) + '</label>';
		} );
		kit.extra_blocks.forEach( function ( b ) {
			var on = p.extras.indexOf( b.name ) >= 0;
			h += '<label class="pf-tag pf-tag-extra' + ( on ? ' is-on' : '' ) + '"><input type="checkbox" data-bind="pageextra.' + u + '" value="' + esc( b.name ) + '"' + ( on ? ' checked' : '' ) + '> ' + esc( b.name ) + '</label>';
		} );
		h += '</div><p class="pf-muted pf-small">Ticked characters send their reference art with this page.</p>';

		// What was sent.
		var op = state.openPrompt[ p.uid ];
		h += '<details' + ( op || p.prompt_override ? ' open' : '' ) + '><summary data-action="show-prompt" data-uid="' + u + '">Full prompt sent to Nano Banana</summary>';
		if ( curVer && curVer.prompt && ! op ) {
			h += '<p class="description">Sent for the art shown:</p><pre class="pf-prompt">' + esc( curVer.prompt ) + '</pre>';
		}
		if ( op ) {
			h += '<p class="description">What "Generate" will send now, with these reference images:</p><pre class="pf-prompt">' + esc( op.prompt ) + '</pre><div class="pf-refs">';
			op.refs.forEach( function ( r ) {
				h += '<figure><img src="' + esc( r.thumb ) + '" alt="" title="' + esc( r.title ) + '"></figure>';
			} );
			h += '</div>';
		}
		h += '<p class="description">To hand-write the whole prompt instead, put it here (leave empty to use the starter and prompt above):</p>' +
			'<textarea rows="3" class="large-text code" data-bind="page.' + u + '.prompt_override">' + esc( p.prompt_override ) + '</textarea></details>';

		// Review.
		if ( review ) {
			h += '<div class="pf-review pf-review-' + esc( review.verdict ) + '"><strong>Claude\'s review: ' + esc( { approve: 'ready to use', edit: 'needs a small fix', redraw: 'needs a redraw' }[ review.verdict ] || review.verdict ) + '</strong>';
			if ( review.issues.length ) {
				h += '<ul>' + review.issues.map( function ( x ) {
					return '<li>' + esc( x ) + '</li>';
				} ).join( '' ) + '</ul>';
			}
			if ( review.edit_instruction ) {
				h += '<p>' + btn( 'apply-review-edit', 'Apply suggested fix with Nano Banana', 'data-uid="' + u + '"' + ( busy ? ' disabled' : '' ) ) + ' <span class="pf-muted">' + esc( review.edit_instruction ) + '</span></p>';
			}
			h += '</div>';
		}

		h += '<div class="pf-actions">' +
			'<input class="regular-text" data-bind="instr.' + u + '" value="' + esc( ( state.instr && state.instr[ p.uid ] ) || '' ) + '" placeholder="Change request (e.g. make Pip look scared; fix the misspelled caption)"> ' +
			btn( 'refine', 'Rewrite prompt', 'data-uid="' + u + '"' + ( busy ? ' disabled' : '' ) ) + ' ' +
			btn( 'edit-image', 'Edit image', 'data-uid="' + u + '"' + ( busy || ! p.current ? ' disabled' : '' ) ) +
			( busy ? ' <span class="spinner is-active"></span> ' + esc( busy ) : '' ) +
			'</div>';
		h += '</div></div></section>';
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
			case 'np':
				state.newPerson[ parts[ 1 ] ] = el.type === 'radio' ? el.value : val;
				if ( el.type === 'radio' || parts[ 1 ] === 'cls' || parts[ 1 ] === 'first' || parts[ 1 ] === 'last' ) {
					render();
				}
				return;
			case 'pw':
				state.pwValue = val;
				return;
			case 'gemini_model_pick':
				if ( val !== 'custom' ) {
					app.querySelector( '[name="gemini_model"]' ).value = val;
				}
				return;
			case 'assist':
				state.assist = val;
				return;
			case 'ns':
				state.newSeries[ parts[ 1 ] ] = val;
				return;
			case 'ni':
				state.newIssue[ parts[ 1 ] ] = val;
				if ( parts[ 1 ] === 'series_id' ) {
					state.newIssue.number = 0;
					render();
				}
				return;
			case 'style':
				s.kit[ 'style_' + parts[ 1 ] ] = val;
				break;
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
				var ch = s.kit.characters[ +parts[ 1 ] ];
				if ( parts[ 2 ] === 'name' ) {
					// Keep the block's leading "NAME:" in step with the new name.
					var oldPrefix = ( ch.name || '' ).toUpperCase() + ':';
					if ( ch.block && ch.block.indexOf( oldPrefix ) === 0 && ch.name ) {
						ch.block = val.toUpperCase() + ':' + ch.block.slice( oldPrefix.length );
						var blockEl = app.querySelector( '[data-bind="char.' + parts[ 1 ] + '.block"]' );
						if ( blockEl ) {
							blockEl.value = ch.block;
						}
					}
				}
				ch[ parts[ 2 ] ] = val;
				break;
			case 'issue':
				state.issue[ parts[ 1 ] ] = parts[ 1 ] === 'number' ? parseInt( val, 10 ) || 0 : ( parts[ 1 ] === 'continuity' ? ( val ? 1 : 0 ) : val );
				break;
			case 'plan':
				if ( parts[ 1 ] === 'count' ) {
					state.planCount = parseInt( val, 10 ) || 0;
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
				var kitNow = state.current.kit;
				var picked = listKey === 'characters' ? entryFor( kitNow, el.value ) : null;
				var list = pg[ listKey ].filter( function ( x ) {
					return picked ? entryFor( kitNow, x ) !== picked : x.toLowerCase() !== el.value.toLowerCase();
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

	/** Remember each entry's saved name, so a rename can be carried into the issues. */
	function markNames( s ) {
		( s && s.kit ? s.kit.characters : [] ).forEach( function ( c ) {
			c._orig = c.name;
		} );
		return s;
	}

	function saveSeries() {
		var s = state.current;
		if ( s.kit.characters.some( function ( c ) {
			return ! c.name.trim();
		} ) ) {
			return Promise.reject( { message: 'Give every character a name before saving.' } );
		}
		return call( '/series/' + s.id, 'POST', { title: s.title, bible: s.bible, kit: s.kit } ).then( function ( res ) {
			state.current = markNames( res );
			state.dirty = false;
		} );
	}

	function issuePayload() {
		var is = state.issue;
		return {
			title: is.title, number: is.number, synopsis: is.synopsis, aspect_ratio: is.aspect_ratio,
			image_size: is.image_size, lettering: is.lettering, continuity: is.continuity,
			plot: is.plot, lesson: is.lesson, prompt_mode: is.prompt_mode, starter: is.starter, notes: is.notes,
			pages: is.pages.map( function ( p ) {
				return {
					uid: p.uid, label: p.label, kind: p.kind, summary: p.summary, script: p.script,
					characters: p.characters, extras: p.extras, prompt_override: p.prompt_override,
					approved: p.approved, current: p.current, sketch: p.sketch || 0,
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
			[ 'title', 'number', 'synopsis', 'aspect_ratio', 'image_size', 'lettering', 'continuity', 'plot', 'lesson', 'prompt_mode', 'starter', 'notes' ].forEach( function ( k ) {
				server[ k ] = local[ k ];
			} );
		}
		state.issue = server;
		state.issues.forEach( function ( i ) {
			if ( i.id === server.id ) {
				i.title = server.title;
				i.number = server.number;
			}
		} );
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
					s.update = s.update || ( state.settings && state.settings.update );
					state.settings = s;
					notice( 'Settings saved.' );
				} );
			} );
		},
		'update-check': function () {
			return job( 'update', 'Checking GitHub for a new version', function () {
				return call( '/settings/update-check', 'POST', {} ).then( function ( r ) {
					if ( state.settings ) {
						state.settings.update = r;
					}
					if ( r.error ) {
						return notice( 'Update check failed: ' + r.error, 'error' );
					}
					notice( r.available ? 'Version ' + r.latest + ' is available. You have ' + r.installed + '.' : 'You have the latest version (' + r.installed + ').' );
				} );
			} );
		},
		'update-install': function () {
			return job( 'update', 'Installing the new version of Panel Forge', function () {
				return call( '/settings/update-install', 'POST', {} ).then( function ( r ) {
					notice( 'Updated to ' + r.installed + '. Reloading…' );
					setTimeout( function () {
						window.location.reload();
					}, 1200 );
				} );
			} );
		},
		'create-person': function () {
			var f = state.newPerson;
			if ( ! f.first.trim() ) {
				return notice( 'Enter a first name.', 'error' );
			}
			return job( 'people', 'Creating the login', function () {
				return call( '/users', 'POST', { first: f.first, last: f.last, 'class': f.cls, mode: f.mode, password: f.mode === 'password' ? f.password : '' } ).then( function ( res ) {
					addInvite( res.user.name, res.invitation, res.existing ? 'This login already existed on the site; it now has Forge access.' : '' );
					state.newPerson = null;
					return reloadPeople();
				} );
			} );
		},
		'copy-invite': function ( el ) {
			var ta = app.querySelector( '[data-invite="' + el.getAttribute( 'data-n' ) + '"]' );
			ta.select();
			var done = function () {
				el.textContent = 'Copied';
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				return navigator.clipboard.writeText( ta.value ).then( done, function () {
					document.execCommand( 'copy' );
					done();
				} );
			}
			document.execCommand( 'copy' );
			done();
		},
		'dismiss-invite': function ( el ) {
			state.invites.splice( +el.getAttribute( 'data-n' ), 1 );
			render();
		},
		'set-password': function ( el ) {
			state.pwFor = +el.getAttribute( 'data-id' );
			state.pwValue = '';
			render();
		},
		'cancel-password': function () {
			state.pwFor = null;
			render();
		},
		'save-password': function ( el ) {
			var id = +el.getAttribute( 'data-id' );
			var u = state.people.users.filter( function ( x ) {
				return x.id === id;
			} )[ 0 ];
			var pw = state.pwValue || '';
			if ( pw && pw.length < 8 ) {
				return notice( 'A password needs at least 8 characters.', 'error' );
			}
			return job( 'people', 'Setting the password', function () {
				return call( '/users/' + id + '/password', 'POST', { password: pw } ).then( function ( res ) {
					state.pwFor = null;
					addInvite( u.name, res.invitation, 'New password set.' );
				} );
			} );
		},
		'make-link': function ( el ) {
			var id = +el.getAttribute( 'data-id' );
			var u = state.people.users.filter( function ( x ) {
				return x.id === id;
			} )[ 0 ];
			return job( 'people', 'Making a link', function () {
				return call( '/users/' + id + '/link', 'POST', {} ).then( function ( res ) {
					addInvite( u.name, res.invitation, 'Their current password keeps working until they use the link.' );
				} );
			} );
		},
		'remove-person': function ( el ) {
			var id = +el.getAttribute( 'data-id' );
			if ( ! window.confirm( 'Remove this person\'s access to Panel Forge? Their WordPress account stays, and you can add them back any time.' ) ) {
				return;
			}
			return job( 'people', 'Removing access', function () {
				return call( '/users/' + id, 'POST', { 'class': '' } ).then( reloadPeople ).then( function () {
					notice( 'Access removed.' );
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
			state.newSeries = null;
			go( '#/new-series' );
		},
		'create-series': function () {
			var f = state.newSeries;
			if ( ! f.title.trim() ) {
				return notice( 'Give the series a title.', 'error' );
			}
			return job( 'create', 'Creating the series', function () {
				return call( '/series', 'POST', { title: f.title, import: importPayload( f.sel ) } ).then( function ( s ) {
					state.newSeries = null;
					state.kits = {};
					location.hash = '#/series/' + s.id;
				} );
			} );
		},
		'open-importer': function () {
			state.importer = { sel: {} };
			state.kits = {};
			render();
			return loadKits( state.current.id );
		},
		'importer-close': function () {
			state.importer = null;
			render();
		},
		'importer-go': function () {
			var payload = importPayload( state.importer.sel );
			return job( 'import', 'Bringing characters in', function () {
				var first = state.dirty ? saveSeries() : Promise.resolve();
				return first.then( function () {
					return call( '/series/' + state.current.id + '/import-characters', 'POST', { import: payload } );
				} ).then( function ( res ) {
					var skipped = res.skipped || [];
					state.current = markNames( res );
					state.importer = null;
					notice( 'Characters added.' + ( skipped.length ? ' Skipped (already here): ' + skipped.join( ', ' ) + '.' : '' ) );
				} );
			} );
		},
		'sample-series': function () {
			return job( 'sample', 'Adding the Otternauts bible and Issue 1 with its art (about a minute)', function () {
				return call( '/series/sample', 'POST', {} ).then( function ( s ) {
					go( '#/series/' + s.id );
				} );
			} );
		},
		'sample-issue': function ( el ) {
			return job( 'sample', 'Adding Issue 1 with its prompts and art (about a minute)', function () {
				return call( '/series/' + el.getAttribute( 'data-id' ) + '/sample-issue', 'POST', {} ).then( function ( i ) {
					go( '#/issue/' + i.id );
				} );
			} );
		},
		'open-series': function ( el ) {
			go( '#/series/' + el.getAttribute( 'data-id' ) );
		},
		'new-issue': function ( el ) {
			state.newIssue = null;
			go( '#/new-issue/' + el.getAttribute( 'data-id' ) );
		},
		'create-issue': function () {
			var f = state.newIssue;
			return job( 'create', f.story ? 'Creating the issue, then Claude writes the full story' : 'Creating the issue', function () {
				return call( '/issues', 'POST', { series_id: +f.series_id, title: f.title, number: +f.number, plot: f.plot, page_count: f.story ? 0 : +f.pages || 0 } ).then( function ( i ) {
					state.issues.push( { id: i.id, title: i.title, series_id: i.series_id, number: i.number, pages: i.pages.length, starter: !! i.starter } );
					if ( ! f.story || ! f.plot.trim() ) {
						return i;
					}
					return call( '/issues/' + i.id + '/story', 'POST', { page_count: +f.pages || 22 } ).catch( function ( e ) {
						notice( 'The issue was created, but the story failed: ' + errMsg( e ), 'error' );
						return i;
					} );
				} ).then( function ( i ) {
					state.newIssue = null;
					state.planCount = +f.pages || 0;
					location.hash = '#/issue/' + i.id;
				} );
			} );
		},
		story: function () {
			var is = state.issue;
			var drawnOrWritten = is.pages.filter( function ( p ) {
				return p.versions.length;
			} ).length;
			if ( is.synopsis && ! window.confirm( 'Claude will rewrite the full story and refill the idea boxes of pages without art' + ( drawnOrWritten ? ' (' + drawnOrWritten + ' pages with art keep theirs)' : '' ) + '. Continue?' ) ) {
				return;
			}
			var count = state.planCount || is.pages.filter( function ( p ) {
				return p.kind === 'page';
			} ).length || 22;
			return job( 'story', 'Claude is writing the full story', function () {
				return saveIfDirty().then( function () {
					return call( '/issues/' + is.id + '/story', 'POST', { page_count: count } );
				} ).then( function ( res ) {
					state.issue = res;
					state.dirty = false;
					notice( 'Story written, with an idea for every page. Use "Make into prompt" on a page, or "Make all prompts with Claude".' );
				} );
			} );
		},
		'toggle-starter': function () {
			state.openStarter = ! state.openStarter;
			render();
		},
		'starter-default': function () {
			if ( state.issue.starter && ! window.confirm( 'Replace this issue\'s session starter with one built from the bible\'s prompt kit?' ) ) {
				return;
			}
			return saveIfDirty().then( function () {
				return call( '/issues/' + state.issue.id + '/starter-default', 'POST', {} );
			} ).then( function ( r ) {
				state.issue.starter = r.starter;
				state.dirty = true;
				render();
			} );
		},
		idea: function ( el ) {
			var uid = el.getAttribute( 'data-uid' );
			var p = findPage( uid );
			if ( ! ( p.summary || '' ).trim() && ! p.sketch ) {
				return notice( 'Type an idea or load a sketch first.', 'error' );
			}
			return pageJob( uid, 'Claude is making the prompt', 'idea' );
		},
		'remove-sketch': function ( el ) {
			findPage( el.getAttribute( 'data-uid' ) ).sketch = 0;
			state.dirty = true;
			return saveIssue().then( render );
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
			var list = state.current.kit.characters;
			list.push( { name: '', block: '', refs: [], idea: '', sketch: 0, previews: [] } );
			state.dirty = true;
			render();
			var inp = app.querySelector( '[data-bind="char.' + ( list.length - 1 ) + '.name"]' );
			if ( inp ) {
				inp.scrollIntoView( { block: 'center' } );
				inp.focus();
			}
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
		jump: function ( el ) {
			var t = document.getElementById( el.getAttribute( 'data-to' ) );
			if ( t ) {
				t.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				var inp = t.querySelector( '.pf-char-name' );
				if ( inp ) {
					inp.focus( { preventScroll: true } );
				}
			}
		},
		'entry-show': function ( el ) {
			state.entryShow = state.entryShow || {};
			state.entryShow[ el.getAttribute( 'data-key' ) ] = +el.getAttribute( 'data-id' );
			render();
		},
		'entry-use': function ( el ) {
			var s = state.current;
			var id = +el.getAttribute( 'data-id' );
			var list = el.getAttribute( 'data-target' ) === 'style' ? s.kit.style_refs : s.kit.characters[ +el.getAttribute( 'data-i' ) ].refs;
			if ( list.indexOf( id ) < 0 ) {
				list.unshift( id );
			}
			state.dirty = true;
			return actions[ 'save-series' ]();
		},
		'entry-unsketch': function ( el ) {
			var s = state.current;
			if ( el.getAttribute( 'data-target' ) === 'style' ) {
				s.kit.style_sketch = 0;
			} else {
				s.kit.characters[ +el.getAttribute( 'data-i' ) ].sketch = 0;
			}
			state.dirty = true;
			render();
		},
		'entry-prompt': function ( el ) {
			var target = el.getAttribute( 'data-target' );
			var i = +el.getAttribute( 'data-i' );
			var s = state.current;
			var e = target === 'style' ? { idea: s.kit.style_idea, sketch: s.kit.style_sketch } : s.kit.characters[ i ];
			if ( ! ( e.idea || '' ).trim() && ! e.sketch ) {
				return notice( 'Type an idea or load a sketch first.', 'error' );
			}
			return job( 'entry-' + target + i, 'Claude is making the prompt', function () {
				var first = state.dirty ? saveSeries() : Promise.resolve();
				return first.then( function () {
					return call( '/series/' + s.id + '/entry-prompt', 'POST', { target: target, index: i } );
				} ).then( function ( r ) {
					if ( target === 'style' ) {
						state.current.kit.style_block = r.block;
					} else {
						state.current.kit.characters[ i ].block = r.block;
					}
					state.dirty = true;
					notice( 'Prompt updated. Read it over, then save and generate a preview.' );
				} );
			} );
		},
		'entry-preview': function ( el ) {
			var target = el.getAttribute( 'data-target' );
			var i = +el.getAttribute( 'data-i' );
			var key = 'entry-' + target + i;
			return job( key, 'Nano Banana is drawing a preview', function () {
				var first = state.dirty ? saveSeries() : Promise.resolve();
				return first.then( function () {
					return call( '/series/' + state.current.id + '/preview', 'POST', { target: target, index: i } );
				} ).then( function ( res ) {
					state.current = markNames( res );
					state.dirty = false;
					if ( state.entryShow ) {
						delete state.entryShow[ key ];
					}
				} );
			} );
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

	function personClass( id, cls ) {
		return job( 'people', 'Saving', function () {
			return call( '/users/' + id, 'POST', { 'class': cls } ).then( reloadPeople ).then( function () {
				notice( 'Class changed.' );
			} );
		} );
	}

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
	function postFile( path, file, fields ) {
		var fd = new FormData();
		fd.append( 'file', file, file.name );
		Object.keys( fields || {} ).forEach( function ( k ) {
			fd.append( k, fields[ k ] );
		} );
		return api( { url: PF.root + path, method: 'POST', body: fd } );
	}

	/** Match an art file to a page by its name: cover.jpg, page-07.png, p7.jpg, "Page 7.jpg". */
	function pageForFile( name ) {
		var pages = state.issue.pages;
		if ( /cover/i.test( name ) ) {
			return pages.filter( function ( p ) {
				return p.kind === 'cover';
			} )[ 0 ];
		}
		var m = name.match( /(?:page|^p)[\s_\-]*0*(\d+)/i ) || name.match( /^0*(\d+)\b/ );
		if ( ! m ) {
			return null;
		}
		var n = parseInt( m[ 1 ], 10 );
		var byLabel = pages.filter( function ( p ) {
			return new RegExp( '^page\\s+0*' + n + '\\b', 'i' ).test( p.label );
		} )[ 0 ];
		if ( byLabel ) {
			return byLabel;
		}
		return pages.filter( function ( p ) {
			return p.kind === 'page';
		} )[ n - 1 ] || null;
	}

	function onFile( input ) {
		var kind = input.getAttribute( 'data-file' );
		var files = Array.prototype.slice.call( input.files || [] );
		input.value = '';
		if ( ! files.length ) {
			return;
		}
		if ( kind === 'page-art' || kind === 'page-sketch' ) {
			var uid = input.getAttribute( 'data-uid' );
			return job( 'page-' + uid, kind === 'page-art' ? 'Uploading art' : 'Loading sketch', function () {
				return saveIfDirty().then( function () {
					return postFile( '/issues/' + state.issue.id + '/pages/' + uid + '/attach', files[ 0 ], { role: kind === 'page-art' ? 'art' : 'sketch' } );
				} ).then( function ( res ) {
					mergeIssue( res, uid );
				} );
			} );
		}
		if ( kind === 'bulk-art' ) {
			var matched = [];
			var missed = [];
			files.forEach( function ( f ) {
				var p = pageForFile( f.name );
				if ( p ) {
					matched.push( [ p.uid, f ] );
				} else {
					missed.push( f.name );
				}
			} );
			return job( 'bulk', 'Adding ' + matched.length + ' art files', function () {
				var chain = saveIfDirty();
				matched.forEach( function ( m, n ) {
					chain = chain.then( function () {
						state.busy.bulk = 'Adding art ' + ( n + 1 ) + ' of ' + matched.length;
						render();
						return postFile( '/issues/' + state.issue.id + '/pages/' + m[ 0 ] + '/attach', m[ 1 ], { role: 'art' } ).then( function ( res ) {
							mergeIssue( res, m[ 0 ] );
						} );
					} );
				} );
				return chain.then( function () {
					notice( 'Added art to ' + matched.length + ' page' + ( matched.length === 1 ? '' : 's' ) + '.' + ( missed.length ? ' No page matched: ' + missed.join( ', ' ) + ' (name files cover, page-01, page-02…).' : '' ), missed.length ? 'error' : 'info' );
				} );
			} );
		}
		if ( kind === 'entry-sketch' ) {
			var target = input.getAttribute( 'data-target' );
			var i = +input.getAttribute( 'data-i' );
			var s = state.current;
			return job( 'entry-' + target + i, 'Loading sketch', function () {
				var first = state.dirty ? saveSeries() : Promise.resolve();
				return first.then( function () {
					return postFile( '/series/' + s.id + '/sketch', files[ 0 ], { target: target, index: i } );
				} ).then( function ( r ) {
					s.media[ r.attachment.id ] = r.attachment;
					if ( target === 'style' ) {
						s.kit.style_sketch = r.attachment.id;
					} else {
						s.kit.characters[ i ].sketch = r.attachment.id;
					}
					return saveSeries();
				} );
			} );
		}
	}

	app.addEventListener( 'change', function ( e ) {
		if ( e.target.getAttribute && e.target.getAttribute( 'data-file' ) ) {
			return onFile( e.target );
		}
		if ( e.target.getAttribute && e.target.getAttribute( 'data-import' ) ) {
			var sid = e.target.getAttribute( 'data-import' );
			var sel = state.importer ? state.importer.sel : state.newSeries.sel;
			sel[ sid ] = sel[ sid ] || {};
			sel[ sid ][ e.target.value ] = e.target.checked;
			return render();
		}
		if ( e.target.getAttribute && e.target.getAttribute( 'data-issue-menu' ) ) {
			var v = e.target.value;
			if ( v === 'new' ) {
				state.newIssue = null;
				go( '#/new-issue' );
				return render();
			}
			if ( v ) {
				go( '#/issue/' + v );
			}
			return render();
		}
		if ( e.target.getAttribute && e.target.getAttribute( 'data-upload' ) ) {
			if ( e.target.files && e.target.files.length ) {
				uploadFiles( e.target.files );
			}
			return;
		}
		var pc = e.target.getAttribute && e.target.getAttribute( 'data-person-class' );
		if ( pc ) {
			return personClass( +pc, e.target.value );
		}
		if ( e.target.tagName === 'SELECT' || e.target.type === 'checkbox' || e.target.type === 'radio' ) {
			onInput( e );
		}
	} );
	app.addEventListener( 'input', function ( e ) {
		// Selects and checkboxes are handled on change only.
		if ( e.target.tagName === 'SELECT' || e.target.type === 'checkbox' || e.target.type === 'radio' ) {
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
