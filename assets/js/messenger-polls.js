/**
 * Messenger Polls — front-end + admin behavior.
 * Vanilla JS, no dependencies, no external APIs. Talks only to admin-ajax.php.
 */
( function () {
	'use strict';

	/* ------------------------------------------------------------------
	 * Toast notifications
	 * ---------------------------------------------------------------- */

	function getToastRegion() {
		var region = document.getElementById( 'mp-toast-region' );
		if ( ! region ) {
			region = document.createElement( 'div' );
			region.id = 'mp-toast-region';
			region.setAttribute( 'aria-live', 'polite' );
			region.setAttribute( 'role', 'status' );
			document.body.appendChild( region );
		}
		return region;
	}

	var ICONS = {
		success: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M5 13L9 17L19 7" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		error: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M12 8V13" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><circle cx="12" cy="16.2" r="1" fill="currentColor"/><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/></svg>',
		info: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><path d="M12 11V16" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><circle cx="12" cy="8" r="1" fill="currentColor"/></svg>'
	};

	function showToast( message, type ) {
		type = type || 'info';
		var region = getToastRegion();

		var toast = document.createElement( 'div' );
		toast.className = 'mp-toast mp-toast--' + type;
		toast.innerHTML = '<span class="mp-toast-icon">' + ( ICONS[ type ] || ICONS.info ) + '</span><span class="mp-toast-text"></span>';
		toast.querySelector( '.mp-toast-text' ).textContent = message;

		region.appendChild( toast );

		window.setTimeout( function () {
			toast.classList.add( 'mp-toast--out' );
			toast.addEventListener( 'animationend', function () {
				toast.remove();
			} );
		}, 3200 );
	}

	/* ------------------------------------------------------------------
	 * Bar animation helper — reads data-target-width and animates to it
	 * on the next frame so the CSS transition actually plays.
	 * ---------------------------------------------------------------- */

	function animateBars( container ) {
		var bars = container.querySelectorAll( '.mp-bar-fill' );
		bars.forEach( function ( bar ) {
			var target = bar.getAttribute( 'data-target-width' ) || '0';
			bar.style.width = '0%';
			window.requestAnimationFrame( function () {
				window.requestAnimationFrame( function () {
					bar.style.width = target + '%';
				} );
			} );
		} );
	}

	function revealResults( wrap ) {
		wrap.hidden = false;
		wrap.classList.add( 'mp-open' );
		animateBars( wrap );
	}

	/* ------------------------------------------------------------------
	 * AJAX helper (fetch-based, falls back gracefully)
	 * ---------------------------------------------------------------- */

	function postAjax( data ) {
		var body = new FormData();
		Object.keys( data ).forEach( function ( key ) {
			var val = data[ key ];
			if ( Array.isArray( val ) ) {
				val.forEach( function ( v ) {
					body.append( key + '[]', v );
				} );
			} else {
				body.append( key, val );
			}
		} );

		return fetch( MP_Data.ajax_url, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json().then( function ( json ) {
				return { ok: response.ok, json: json };
			} );
		} );
	}

	/* ------------------------------------------------------------------
	 * Rebuild the results markup inside a card from a results object
	 * returned by the server (keeps JS + PHP rendering logic in sync
	 * by mirroring the same structure MP_Shortcode::render_results_markup outputs).
	 * ---------------------------------------------------------------- */

	function renderResults( wrap, resultsData, yourChoices, showVoters ) {
		yourChoices = yourChoices || [];
		var options = resultsData.options || [];
		var total = resultsData.total || 0;
		var voters = resultsData.voters || 0;

		var maxVotes = 0;
		options.forEach( function ( o ) {
			maxVotes = Math.max( maxVotes, o.votes );
		} );

		var html = '<div class="mp-results" data-total="' + total + '">';

		options.forEach( function ( opt ) {
			var isMine = yourChoices.indexOf( opt.id ) !== -1;
			var isLeader = maxVotes > 0 && opt.votes === maxVotes;
			var classes = [ 'mp-result-row' ];
			if ( isMine ) classes.push( 'mp-result-row--mine' );
			if ( isLeader ) classes.push( 'mp-result-row--leader' );

			html += '<div class="' + classes.join( ' ' ) + '" data-option-id="' + opt.id + '">';
			html += '<div class="mp-result-label-row">';
			html += '<span class="mp-result-text">' + escapeHtml( opt.text );
			if ( isMine ) {
				html += '<svg class="mp-result-check" viewBox="0 0 24 24" width="13" height="13" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M5 13L9 17L19 7" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
			}
			html += '</span>';
			html += '<span class="mp-result-percent">' + opt.percent + '%</span>';
			html += '</div>';
			html += '<div class="mp-bar-track"><div class="mp-bar-fill" style="width:0%;" data-target-width="' + opt.percent + '"></div></div>';
			html += '<span class="mp-result-votes">' + opt.votes + ( opt.votes === 1 ? ' vote' : ' votes' ) + '</span>';
			html += '</div>';
		} );

		if ( showVoters ) {
			html += '<div class="mp-results-footer">' + voters + ( voters === 1 ? ' person voted' : ' people voted' ) + '</div>';
		}

		html += '</div>';

		wrap.innerHTML = html;
	}

	function escapeHtml( str ) {
		var div = document.createElement( 'div' );
		div.textContent = str;
		return div.innerHTML;
	}

	/* ------------------------------------------------------------------
	 * Wire up a single poll card
	 * ---------------------------------------------------------------- */

	function initCard( card ) {
		if ( card.dataset.mpInit === '1' ) {
			return;
		}
		card.dataset.mpInit = '1';

		var pollId = card.getAttribute( 'data-poll-id' );
		var nonce = card.getAttribute( 'data-nonce' );
		var form = card.querySelector( '.mp-poll-form' );
		var resultsWrap = card.querySelector( '.mp-results-wrap' );
		var viewResultsBtn = card.querySelector( '.mp-view-results-link' );

		// Animate any results that are already visible on load (e.g. already voted).
		if ( resultsWrap && resultsWrap.classList.contains( 'mp-results-wrap--visible' ) ) {
			animateBars( resultsWrap );
		}

		if ( viewResultsBtn && resultsWrap ) {
			viewResultsBtn.addEventListener( 'click', function () {
				if ( resultsWrap.hidden ) {
					revealResults( resultsWrap );
					viewResultsBtn.textContent = viewResultsBtn.getAttribute( 'data-hide-text' ) || 'Hide results';
					viewResultsBtn.setAttribute( 'data-hide-text', 'Hide results' );
				} else {
					resultsWrap.hidden = true;
					resultsWrap.classList.remove( 'mp-open' );
					viewResultsBtn.textContent = 'View results';
				}
			} );
		}

		if ( ! form ) {
			return;
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();

			var checked = form.querySelectorAll( '.mp-option-input:checked' );
			if ( ! checked.length ) {
				var btn = form.querySelector( '.mp-vote-btn' );
				if ( btn ) {
					btn.classList.add( 'mp-shake' );
					window.setTimeout( function () {
						btn.classList.remove( 'mp-shake' );
					}, 400 );
				}
				showToast( MP_Data.i18n.select_option, 'error' );
				return;
			}

			var optionIds = Array.prototype.map.call( checked, function ( el ) {
				return el.value;
			} );

			var submitBtn = form.querySelector( '.mp-vote-btn' );
			submitBtn.disabled = true;
			submitBtn.classList.add( 'mp-loading' );

			postAjax( {
				action: 'mp_vote',
				poll_id: pollId,
				nonce: nonce,
				option_ids: optionIds
			} )
				.then( function ( res ) {
					submitBtn.classList.remove( 'mp-loading' );

					var payload = res.json && res.json.data ? res.json.data : {};

					if ( res.json && res.json.success ) {
						renderResults( resultsWrap, payload.results, payload.your_choices, payload.show_voters !== false );
						form.style.display = 'none';
						revealResults( resultsWrap );

						var note = document.createElement( 'p' );
						note.className = 'mp-voted-note';
						note.innerHTML = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M5 13L9 17L19 7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg> You voted on this poll';
						card.querySelector( '.mp-poll-body' ).appendChild( note );

						showToast( payload.message || MP_Data.i18n.vote_success, 'success' );
					} else {
						submitBtn.disabled = false;

						if ( payload.code === 'already_voted' && payload.results ) {
							renderResults( resultsWrap, payload.results, [], true );
							form.style.display = 'none';
							revealResults( resultsWrap );
						}

						showToast( payload.message || MP_Data.i18n.generic_error, 'error' );
					}
				} )
				.catch( function () {
					submitBtn.disabled = false;
					submitBtn.classList.remove( 'mp-loading' );
					showToast( MP_Data.i18n.network_error, 'error' );
				} );
		} );
	}

	function initAllCards( root ) {
		var cards = ( root || document ).querySelectorAll( '.mp-poll-card:not(.mp-poll-card--error)' );
		cards.forEach( initCard );
	}

	/* ------------------------------------------------------------------
	 * Admin: dynamic option rows on the Add/Edit Poll screen
	 * ---------------------------------------------------------------- */

	function initAdminOptionRepeater() {
		var repeater = document.getElementById( 'mp-options-repeater' );
		var addBtn = document.getElementById( 'mp-add-option' );
		var template = document.getElementById( 'mp-option-template' );

		if ( ! repeater || ! addBtn || ! template ) {
			return;
		}

		var index = repeater.querySelectorAll( '.mp-option-row' ).length;

		addBtn.addEventListener( 'click', function () {
			var html = template.innerHTML.replace( /__INDEX__/g, index );
			var wrapper = document.createElement( 'div' );
			wrapper.innerHTML = html.trim();
			repeater.appendChild( wrapper.firstChild );
			index++;
		} );

		repeater.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.mp-remove-option' );
			if ( ! btn ) {
				return;
			}
			var rows = repeater.querySelectorAll( '.mp-option-row' );
			if ( rows.length <= 2 ) {
				showToast( 'A poll needs at least two options.', 'error' );
				return;
			}
			btn.closest( '.mp-option-row' ).remove();
		} );
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ---------------------------------------------------------------- */

	document.addEventListener( 'DOMContentLoaded', function () {
		if ( typeof MP_Data !== 'undefined' ) {
			initAllCards( document );
		}
		initAdminOptionRepeater();
	} );
} )();
