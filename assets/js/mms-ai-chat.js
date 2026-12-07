( function () {
	'use strict';

	function initMmsAiChat() {
	var config = window.mmsAiChat;
	if ( ! config || ! config.ajaxUrl || ! config.nonce ) {
		return;
	}

	var root = document.getElementById( 'mms-ai-chat' );
	if ( ! root ) {
		return;
	}

	var panel = document.getElementById( 'mms-ai-chat-panel' );
	var openButton = root.querySelector( '[data-mms-ai-open]' );
	var closeButton = root.querySelector( '[data-mms-ai-close]' );
	var clearButton = root.querySelector( '[data-mms-ai-clear]' );
	var messages = document.getElementById( 'mms-ai-chat-messages' );
	var form = root.querySelector( '[data-mms-ai-form]' );
	var input = document.getElementById( 'mms-ai-chat-input' );
	var sendButton = form.querySelector( '.mms-ai-chat__send' );
	var count = root.querySelector( '[data-mms-ai-count]' );
	var typing = root.querySelector( '[data-mms-ai-typing]' );
	var errorBox = root.querySelector( '[data-mms-ai-error]' );
	var errorText = root.querySelector( '[data-mms-ai-error-text]' );
	var retryButton = root.querySelector( '[data-mms-ai-retry]' );
	var dismissButton = root.querySelector( '[data-mms-ai-dismiss]' );
	var strings = config.strings || {};
	var maxLength = Number( config.maxMessageLength ) || 800;
	var maxHistory = Number( config.maxHistoryMessages ) || 0;
	var history = [];
	var busy = false;
	var lastFailed = null;
	var request = null;
	var requestGeneration = 0;
	var retryTimer = null;
	var retryAvailableAt = 0;

	function setText( node, value ) {
		node.textContent = String( value || '' );
	}

	function setBusy( value ) {
		busy = Boolean( value );
		input.disabled = busy;
		sendButton.disabled = busy || ! input.value.trim();
		typing.hidden = ! busy;
		root.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
		if ( ! busy ) {
			resizeInput();
			input.focus();
		}
	}

	function resizeInput() {
		input.style.height = 'auto';
		input.style.height = Math.min( input.scrollHeight, 112 ) + 'px';
	}

	function updateCount() {
		var length = Array.from( input.value ).length;
		setText( count, length + ' / ' + maxLength );
		sendButton.disabled = busy || '' === input.value.trim();
	}

	function scrollToLatest() {
		window.requestAnimationFrame( function () {
			messages.scrollTop = messages.scrollHeight;
		} );
	}

	function addMessage( role, content ) {
		var row = document.createElement( 'div' );
		var bubble = document.createElement( 'div' );
		row.className = 'mms-ai-chat__message mms-ai-chat__message--' + ( 'user' === role ? 'user' : 'assistant' );
		bubble.className = 'mms-ai-chat__bubble';
		setText( bubble, content );
		row.appendChild( bubble );
		messages.appendChild( row );
		scrollToLatest();
		return row;
	}

	function remember( role, content ) {
		history.push( { role: role, content: content } );
		if ( history.length > maxHistory ) {
			history = history.slice( history.length - maxHistory );
		}
	}

	function hideQuickPrompts() {
		var quick = messages.querySelector( '[data-mms-ai-quick]' );
		if ( quick ) {
			quick.hidden = true;
		}
	}

	function clearRetryTimer() {
		if ( retryTimer ) {
			window.clearInterval( retryTimer );
			retryTimer = null;
		}
		retryAvailableAt = 0;
	}

	function hideError() {
		clearRetryTimer();
		errorBox.hidden = true;
		setText( errorText, '' );
		retryButton.hidden = false;
	}

	function showError( message, retryAfter, canRetry ) {
		clearRetryTimer();
		setText( errorText, message || strings.genericError || 'Something went wrong. Please try again.' );
		errorBox.hidden = false;
		retryButton.hidden = true;

		var seconds = Math.max( 0, Number( retryAfter ) || 0 );
		if ( seconds > 0 ) {
			retryAvailableAt = Date.now() + ( seconds * 1000 );
			retryButton.hidden = false;
			retryButton.disabled = true;
			retryTimer = window.setInterval( function () {
				var remaining = Math.ceil( ( retryAvailableAt - Date.now() ) / 1000 );
				if ( remaining <= 0 ) {
					clearRetryTimer();
					retryButton.disabled = false;
					return;
				}
				setText( errorText, ( strings.wait || 'Please wait %s before trying again.' ).replace( '%s', String( remaining ) ) );
			}, 1000 );
			setText( errorText, ( strings.wait || 'Please wait %s before trying again.' ).replace( '%s', String( seconds ) ) );
			return;
		}

		retryButton.disabled = false;
		retryButton.hidden = ! canRetry;
	}

	function openChat() {
		panel.hidden = false;
		root.classList.add( 'is-open' );
		openButton.setAttribute( 'aria-expanded', 'true' );
		input.focus();
		scrollToLatest();
	}

	function closeChat() {
		panel.hidden = true;
		root.classList.remove( 'is-open' );
		openButton.setAttribute( 'aria-expanded', 'false' );
		openButton.focus();
	}

	function clearChat() {
		requestGeneration++;
		if ( request ) {
			request.abort();
			request = null;
		}

		setBusy( false );
		history = [];
		lastFailed = null;
		input.value = '';
		hideError();
		messages.replaceChildren();

		var welcome = addMessage( 'assistant', config.welcome || '' );
		welcome.setAttribute( 'data-mms-ai-welcome', '' );

		var quick = document.createElement( 'div' );
		quick.className = 'mms-ai-chat__quick';
		quick.setAttribute( 'data-mms-ai-quick', '' );
		( config.quickPrompts || [] ).forEach( function ( prompt ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'mms-ai-chat__quick-button';
			button.setAttribute( 'data-mms-ai-prompt', prompt );
			setText( button, prompt );
			quick.appendChild( button );
		} );
		messages.appendChild( quick );
		updateCount();
		input.focus();
	}

	function responseError( payload, status ) {
		var data = payload && payload.data ? payload.data : {};
		var retryAfter = Number( data.retry_after ) || 0;
		var canRetry = status === 429 || status >= 500 || status === 0;
		return {
			message: data.message || strings.networkError || 'The chat could not be reached. Check your connection and try again.',
			retryAfter: retryAfter,
			canRetry: canRetry
		};
	}

	function send( message, failed ) {
		if ( busy || '' === message.trim() ) {
			return;
		}

		hideError();
		hideQuickPrompts();

		if ( ! failed ) {
			lastFailed = null;
			addMessage( 'user', message );
		}

		var body = new FormData();
		body.append( 'action', 'mms_ai_chat' );
		body.append( 'nonce', config.nonce );
		body.append( 'message', message );
		var sentHistory = ( failed && failed.history ) ? failed.history.slice() : history.slice();
		if ( maxHistory > 0 ) {
			sentHistory = sentHistory.slice( -maxHistory );
		} else {
			sentHistory = [];
		}
		sentHistory.forEach( function ( item, index ) {
			body.append( 'history[' + index + '][role]', item.role );
			body.append( 'history[' + index + '][content]', item.content );
		} );

		setBusy( true );
		input.value = '';
		updateCount();
		var generation = ++requestGeneration;
		request = new AbortController();
		var timeout = window.setTimeout( function () {
			request.abort();
		}, 45000 );

		fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
			body: body,
			signal: request.signal
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( payload ) {
				return { status: response.status, payload: payload };
			} );
		} ).then( function ( result ) {
			window.clearTimeout( timeout );
			if ( generation !== requestGeneration ) {
				return;
			}
			request = null;
			setBusy( false );

			if ( result.payload && result.payload.success && result.payload.data && result.payload.data.reply ) {
				var reply = String( result.payload.data.reply );
				addMessage( 'assistant', reply );
				remember( 'user', message );
				remember( 'assistant', reply );
				lastFailed = null;
				return;
			}

			var error = responseError( result.payload, result.status );
			lastFailed = error.canRetry ? { message: message, history: sentHistory } : null;
			showError( error.message, error.retryAfter, error.canRetry );
		} ).catch( function () {
			window.clearTimeout( timeout );
			if ( generation !== requestGeneration ) {
				return;
			}
			request = null;
			setBusy( false );
			var networkError = {
				message: strings.networkError || 'The chat could not be reached. Check your connection and try again.',
				retryAfter: 0,
				canRetry: true
			};
			lastFailed = { message: message, history: sentHistory };
			showError( networkError.message, 0, true );
		} );
	}

	openButton.addEventListener( 'click', openChat );
	closeButton.addEventListener( 'click', closeChat );
	clearButton.addEventListener( 'click', clearChat );
	dismissButton.addEventListener( 'click', hideError );
	retryButton.addEventListener( 'click', function () {
		if ( lastFailed && ! retryButton.disabled && ! busy ) {
			send( lastFailed.message, lastFailed );
		}
	} );

	form.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		send( input.value.trim(), null );
	} );

	input.addEventListener( 'input', function () {
		var value = Array.from( input.value ).slice( 0, maxLength ).join( '' );
		if ( input.value !== value ) {
			input.value = value;
		}
		updateCount();
		resizeInput();
		if ( ! errorBox.hidden && ! lastFailed ) {
			hideError();
		}
	} );

	input.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key && ! event.shiftKey && ! event.isComposing ) {
			event.preventDefault();
			if ( ! busy && input.value.trim() ) {
				form.requestSubmit();
			}
		}
	} );

	messages.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-mms-ai-prompt]' );
		if ( button && ! busy ) {
			send( button.getAttribute( 'data-mms-ai-prompt' ) || '', null );
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && ! panel.hidden ) {
			closeChat();
		}
	} );

	updateCount();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', initMmsAiChat );
	} else {
		initMmsAiChat();
	}
}() );
