/* global jQuery */
( function ( $ ) {
	'use strict';

	function randomPassword() {
		var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		var result = '';

		if ( window.crypto && window.crypto.getRandomValues ) {
			var values = new Uint32Array( 16 );
			window.crypto.getRandomValues( values );

			$.each( values, function ( i, value ) {
				result += chars.charAt( value % chars.length );
			} );
		} else {
			for ( var i = 0; i < 16; i++ ) {
				result += chars.charAt( Math.floor( Math.random() * chars.length ) );
			}
		}

		return result;
	}

	function reindex( $table, group ) {
		var re = new RegExp( group + '\\[\\d+\\]', 'g' );

		$table.find( 'tbody tr' ).each( function ( i ) {
			var $row = $( this );
			$row.find( '.mms-row-no' ).text( i + 1 );
			$row.find( 'input, select, textarea' ).each( function () {
				var name = $( this ).attr( 'name' );
				if ( ! name ) {
					return;
				}
				$( this ).attr( 'name', name.replace( re, group + '[' + i + ']' ) );
			} );
		} );
	}

	$( function () {
		$( document ).on( 'submit', 'form[data-mms-confirm]', function ( event ) {
			var message = $( this ).attr( 'data-mms-confirm' );

			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		} );

		$( '.mms-settings-form' ).on( 'click', '[data-mms-add]', function () {
			var $button = $( this );
			var tableId = $button.data( 'mms-add' );
			var templateId = $button.data( 'mms-template' );
			var $table = $( '#' + tableId );
			var $template = $( '#' + templateId );

			if ( ! $table.length || ! $template.length ) {
				return;
			}

			var group = tableId === 'mms-types-table' ? 'types' : 'docs';
			var html = $template.html().replace( /__i__/g, $table.find( 'tbody tr' ).length );
			$table.find( 'tbody' ).append( html );
			reindex( $table, group );
			$table.find( 'tbody tr:last-child .mms-input-slug' ).trigger( 'focus' );
		} );

		$( '.mms-settings-form' ).on( 'click', '.mms-remove-row', function () {
			var $table = $( this ).closest( 'table.mms-repeat' );
			$( this ).closest( 'tr' ).remove();
			reindex( $table, $table.attr( 'id' ) === 'mms-types-table' ? 'types' : 'docs' );
		} );

		var $bulkRows = $( '.mms-check-row' ).not( ':disabled' );

		if ( $bulkRows.length ) {
			var $bulkAll = $( '#mms-check-all' );
			var $bulkApply = $( '.mms-bulk-apply' );
			var $bulkCount = $( '.mms-bulk-count' );

			var updateBulkState = function () {
				var selected = $bulkRows.filter( ':checked' ).length;
				$bulkCount.text( selected + ' selected' );
				$bulkApply.prop( 'disabled', 0 === selected );
				$bulkAll.prop( 'checked', selected > 0 && selected === $bulkRows.length );
			};

			$bulkAll.on( 'change', function () {
				$bulkRows.prop( 'checked', this.checked );
				updateBulkState();
			} );

			$bulkRows.on( 'change', updateBulkState );
			updateBulkState();
		}

		var $settingsForm = $( '.mms-settings-form' );
		var $tabs = $settingsForm.find( '.mms-tab' );

		if ( $tabs.length ) {
			var $panels = $settingsForm.find( '.mms-tab-panel' );
			var storageKey = 'mmsSettingsTab';

			var activateTab = function ( key, persist ) {
				var $tab = $tabs.filter( '[data-mms-tab="' + key + '"]' );

				if ( ! $tab.length ) {
					return;
				}

				$tabs.removeClass( 'is-active' ).attr( { 'aria-selected': 'false', tabindex: '-1' } );
				$tab.addClass( 'is-active' ).attr( { 'aria-selected': 'true', tabindex: '0' } );
				$panels.removeClass( 'is-active' );
				$( '#' + $tab.attr( 'aria-controls' ) ).addClass( 'is-active' );

				if ( persist ) {
					try {
						window.localStorage.setItem( storageKey, key );
					} catch ( e ) {}

					if ( window.history && window.history.replaceState ) {
						window.history.replaceState( null, '', '#' + $tab.attr( 'aria-controls' ) );
					}
				}

				window.setTimeout( function () {
					window.dispatchEvent( new Event( 'resize' ) );

					if ( window.tinymce && window.tinymce.editors ) {
						$.each( window.tinymce.editors, function ( i, editor ) {
							try {
								if ( editor.iframeElement && editor.iframeElement.offsetParent !== null ) {
									editor.fire( 'ResizeEditor' );
								}
							} catch ( e ) {}
						} );
					}
				}, 50 );
			};

			$tabs.on( 'click', function () {
				activateTab( $( this ).data( 'mms-tab' ), true );
			} );

			$tabs.on( 'keydown', function ( event ) {
				var index = $tabs.index( this );
				var next = null;

				if ( 37 === event.which ) {
					next = ( index - 1 + $tabs.length ) % $tabs.length;
				} else if ( 39 === event.which ) {
					next = ( index + 1 ) % $tabs.length;
				} else if ( 36 === event.which ) {
					next = 0;
				} else if ( 35 === event.which ) {
					next = $tabs.length - 1;
				}

				if ( null === next ) {
					return;
				}

				event.preventDefault();
				$tabs.eq( next ).trigger( 'focus' );
				activateTab( $tabs.eq( next ).data( 'mms-tab' ), true );
			} );

			var initialKey = '';
			var hash = window.location.hash.replace( '#', '' );

			if ( hash ) {
				var $hashTab = $tabs.filter( function () {
					return $( this ).attr( 'aria-controls' ) === hash;
				} );

				if ( $hashTab.length ) {
					initialKey = $hashTab.data( 'mms-tab' );
				}
			}

			if ( ! initialKey ) {
				try {
					initialKey = window.localStorage.getItem( storageKey ) || '';
				} catch ( e ) {}
			}

			if ( ! initialKey || ! $tabs.filter( '[data-mms-tab="' + initialKey + '"]' ).length ) {
				initialKey = $tabs.filter( '.is-active' ).data( 'mms-tab' ) || $tabs.first().data( 'mms-tab' );
			}

			$settingsForm.addClass( 'mms-tabs-ready' );
			activateTab( initialKey, false );
		}

		var $emailsPanel = $( '#mms-panel-emails' );

		if ( $emailsPanel.length ) {
			var $subTabs = $emailsPanel.find( '.mms-subtab' );
			var $subPanels = $emailsPanel.find( '.mms-subtab-panel' );
			var subStorageKey = 'mmsEmailsSubtab';

			var activateSubTab = function ( key, persist ) {
				var $tab = $subTabs.filter( '[data-mms-subtab="' + key + '"]' );

				if ( ! $tab.length ) {
					return;
				}

				$subTabs.removeClass( 'is-active' ).attr( { 'aria-selected': 'false', tabindex: '-1' } );
				$tab.addClass( 'is-active' ).attr( { 'aria-selected': 'true', tabindex: '0' } );
				$subPanels.removeClass( 'is-active' );
				$( '#' + $tab.attr( 'aria-controls' ) ).addClass( 'is-active' );

				if ( persist ) {
					try {
						window.localStorage.setItem( subStorageKey, key );
					} catch ( e ) {}
				}

				window.setTimeout( function () {
					window.dispatchEvent( new Event( 'resize' ) );

					if ( window.tinymce && window.tinymce.editors ) {
						$.each( window.tinymce.editors, function ( i, editor ) {
							try {
								if ( editor.iframeElement && editor.iframeElement.offsetParent !== null ) {
									editor.fire( 'ResizeEditor' );
								}
							} catch ( e ) {}
						} );
					}
				}, 50 );
			};

			$subTabs.on( 'click', function () {
				activateSubTab( $( this ).data( 'mms-subtab' ), true );
			} );

			$subTabs.on( 'keydown', function ( event ) {
				var index = $subTabs.index( this );
				var next = null;

				if ( 37 === event.which ) {
					next = ( index - 1 + $subTabs.length ) % $subTabs.length;
				} else if ( 39 === event.which ) {
					next = ( index + 1 ) % $subTabs.length;
				}

				if ( null === next ) {
					return;
				}

				event.preventDefault();
				$subTabs.eq( next ).trigger( 'focus' );
				activateSubTab( $subTabs.eq( next ).data( 'mms-subtab' ), true );
			} );

			var initialSub = '';

			try {
				initialSub = window.localStorage.getItem( subStorageKey ) || '';
			} catch ( e ) {}

			if ( ! initialSub || ! $subTabs.filter( '[data-mms-subtab="' + initialSub + '"]' ).length ) {
				initialSub = $subTabs.filter( '.is-active' ).data( 'mms-subtab' ) || $subTabs.first().data( 'mms-subtab' );
			}

			$emailsPanel.addClass( 'mms-emails-ready' );
			activateSubTab( initialSub, false );

			$emailsPanel.find( '[data-mms-email-placeholder]' ).on( 'click', function () {
				var tag = $( this ).data( 'mms-email-placeholder' );
				var editorId = $( this ).data( 'mms-editor' );
				var editor = window.tinymce && window.tinymce.get( editorId );

				if ( editor ) {
					editor.insertContent( tag );
					editor.focus();
					return;
				}

				var $textarea = $( '#' + editorId );

				if ( ! $textarea.length ) {
					return;
				}

				var start = $textarea[0].selectionStart;
				var end = $textarea[0].selectionEnd;
				var value = $textarea.val();
				$textarea.val( value.slice( 0, start ) + tag + value.slice( end ) ).trigger( 'focus' );
			} );

			var $previewModal = $emailsPanel.find( '[data-mms-email-preview-modal]' );
			var $previewFrame = $previewModal.find( '[data-mms-email-preview-frame]' );
			var $previewTitle = $previewModal.find( '[data-mms-email-preview-title]' );
			var $previewSubject = $previewModal.find( '[data-mms-email-preview-subject]' );
			var previewReturnFocus = null;

			var closeEmailPreview = function () {
				$previewModal.prop( 'hidden', true );
				$previewFrame.removeAttr( 'srcdoc' );
				$( 'body' ).removeClass( 'mms-modal-open' );

				if ( previewReturnFocus ) {
					previewReturnFocus.focus();
					previewReturnFocus = null;
				}
			};

			$emailsPanel.find( '[data-mms-email-preview]' ).on( 'click', function () {
				var key = String( $( this ).attr( 'data-mms-email-preview' ) );
				var editorId = 'mms-email-' + key + '-body';
				var subject = $emailsPanel.find( '#mms-email-' + key + '-subject' ).val() || '';
				var body = '';
				var editor = window.tinymce && window.tinymce.get( editorId );

				if ( editor ) {
					editor.save();
					body = editor.getContent();
				}

				if ( ! body ) {
					body = $( '#' + editorId ).val() || '';
				}

				previewReturnFocus = this;
				$previewTitle.text( $( this ).attr( 'data-mms-email-preview-label' ) || '' );
				$previewSubject.text( window.mmsAdmin.previewLoading );
				$previewFrame.removeAttr( 'srcdoc' );
				$previewModal.prop( 'hidden', false );
				$( 'body' ).addClass( 'mms-modal-open' );

				$.post( window.mmsAdmin.ajaxUrl, {
					action: 'mms_preview_email',
					nonce: window.mmsAdmin.emailPreviewNonce,
					template: key,
					subject: subject,
					body: body
				} ).done( function ( response ) {
					if ( response && response.success ) {
						$previewSubject.text( response.data.subject );
						$previewFrame[0].srcdoc = response.data.body;
					} else {
						$previewSubject.text( response && response.data ? response.data.message : window.mmsAdmin.errorText );
					}
				} ).fail( function ( xhr ) {
					var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : window.mmsAdmin.errorText;
					$previewSubject.text( message );
				} );
			} );

			$previewModal.find( '[data-mms-close-email-preview]' ).on( 'click', closeEmailPreview );
			$previewModal.on( 'click', function ( event ) {
				if ( event.target === this ) {
					closeEmailPreview();
				}
			} );
			$( document ).on( 'keydown', function ( event ) {
				if ( 27 === event.which && ! $previewModal.prop( 'hidden' ) ) {
					closeEmailPreview();
				}
			} );
		}

		var $companyForm = $( '.mms-company-form' );

		if ( $companyForm.length && window.mmsAdmin ) {
			var $accountMode = $( '#mms-account-mode' );
			var $accountFields = $companyForm.find( '.mms-account-fields' );
			var $attachFields = $companyForm.find( '.mms-attach-fields' );
			var $username = $( '#mms-account-username' );
			var $usernameStatus = $( '#mms-username-status' );
			var $password = $( '#mms-account-password' );
			var $email = $( '#mms-pic-email' );
			var usernameTimer = null;
			var usernameTouched = '' !== $.trim( $username.val() );
			var lastQuery = '';

			var defaultUsernameHint = function () {
				return $username.attr( 'data-mms-default-hint' ) || '';
			};

			var setUsernameStatus = function ( state, text ) {
				$usernameStatus.removeClass( 'is-ok is-bad is-checking' ).addClass( state ? 'is-' + state : '' ).text( text );
			};

			var checkUsername = function () {
				var value = $.trim( $username.val() );

				if ( ! value ) {
					setUsernameStatus( '', defaultUsernameHint() );
					return;
				}

				if ( value === lastQuery ) {
					return;
				}

				lastQuery = value;
				setUsernameStatus( 'checking', window.mmsAdmin.checkingText );

				$.post( window.mmsAdmin.ajaxUrl, {
					action: 'mms_check_username',
					nonce: window.mmsAdmin.usernameNonce,
					username: value
				} ).done( function ( response ) {
					if ( $.trim( $username.val() ) !== value ) {
						return;
					}

					if ( ! response || ! response.success || ! response.data ) {
						setUsernameStatus( 'bad', window.mmsAdmin.errorText );
						return;
					}

					$username
						.attr( 'data-mms-available', response.data.available ? '1' : '0' )
						.attr( 'data-mms-checked', response.data.username );

					setUsernameStatus( response.data.available ? 'ok' : 'bad', response.data.message );
				} ).fail( function () {
					setUsernameStatus( 'bad', window.mmsAdmin.errorText );
				} );
			};

			var suggestUsername = function () {
				var value = $.trim( $email.val() ).toLowerCase();
				var at = value.indexOf( '@' );

				if ( at < 1 ) {
					return '';
				}

				return value
					.slice( 0, at )
					.replace( /[^a-z0-9._-]/g, '' )
					.replace( /^[._-]+|[._-]+$/g, '' )
					.substring( 0, 60 );
			};

			var currentMode = function () {
				return $accountMode.val() || 'none';
			};

			var toggleAccountFields = function () {
				var mode = currentMode();
				var creating = 'create' === mode;
				var attaching = 'attach' === mode;

				$accountFields.toggleClass( 'is-disabled', ! creating ).toggle( creating );
				$accountFields.find( 'input' ).prop( 'disabled', ! creating );
				$attachFields.toggleClass( 'is-disabled', ! attaching ).toggle( attaching );
				$attachFields.find( 'input' ).prop( 'disabled', ! attaching );

				if ( creating && ! usernameTouched && ! $.trim( $username.val() ) ) {
					var suggestion = suggestUsername();

					if ( suggestion ) {
						$username.val( suggestion );
						lastQuery = '';
						checkUsername();
					}
				}
			};

			$username.on( 'input', function () {
				usernameTouched = true;
				lastQuery = '';

				$username.removeAttr( 'data-mms-available data-mms-checked' );
				window.clearTimeout( usernameTimer );

				if ( ! $.trim( $username.val() ) ) {
					setUsernameStatus( '', defaultUsernameHint() );
					return;
				}

				setUsernameStatus( 'checking', window.mmsAdmin.checkingText );
				usernameTimer = window.setTimeout( checkUsername, 400 );
			} );

			$email.on( 'input', function () {
				if ( 'create' !== currentMode() || usernameTouched || $.trim( $username.val() ) ) {
					return;
				}

				var suggestion = suggestUsername();

				if ( suggestion ) {
					$username.val( suggestion );
					lastQuery = '';
					checkUsername();
				}
			} );

			$( '#mms-generate-password' ).on( 'click', function () {
				$password.val( randomPassword() ).trigger( 'focus' );
			} );

			$accountMode.on( 'change', toggleAccountFields );
			toggleAccountFields();

			if ( 'create' === currentMode() && $.trim( $username.val() ) ) {
				checkUsername();
			}

			$companyForm.on( 'submit', function ( event ) {
				if ( 'create' !== currentMode() ) {
					return;
				}

				if ( '0' === $username.attr( 'data-mms-available' ) ) {
					event.preventDefault();
					$username.trigger( 'focus' );
				}
			} );
		}

		var initUsernameCheck = function ( $form, userId ) {
			var $username = $form.find( 'input[name="user_login"]' );
			var $status = $form.find( '.mms-username-status' );

			if ( ! $username.length || ! $status.length ) {
				return;
			}

			if ( ! window.mmsAdmin ) {
				return;
			}

			var usernameTimer = null;
			var lastQuery = '';

			var setUsernameStatus = function ( state, text ) {
				$status.removeClass( 'is-ok is-bad is-checking' ).addClass( state ? 'is-' + state : '' ).text( text );
			};

			var checkUsername = function () {
				var value = $.trim( $username.val() );

				if ( ! value ) {
					setUsernameStatus( '', '' );
					return;
				}

				if ( value === lastQuery ) {
					return;
				}

				lastQuery = value;
				setUsernameStatus( 'checking', window.mmsAdmin.checkingText );

				$.post( window.mmsAdmin.ajaxUrl, {
					action: 'mms_check_username',
					nonce: window.mmsAdmin.usernameNonce,
					username: value,
					user_id: userId || 0
				} ).done( function ( response ) {
					if ( $.trim( $username.val() ) !== value ) {
						return;
					}

					if ( ! response || ! response.success || ! response.data ) {
						setUsernameStatus( 'bad', window.mmsAdmin.errorText );
						return;
					}

					$username
						.attr( 'data-mms-available', response.data.available ? '1' : '0' )
						.attr( 'data-mms-checked', response.data.username );

					setUsernameStatus( response.data.available ? 'ok' : 'bad', response.data.message );
				} ).fail( function () {
					setUsernameStatus( 'bad', window.mmsAdmin.errorText );
				} );
			};

			$username.on( 'input', function () {
				lastQuery = '';
				$username.removeAttr( 'data-mms-available data-mms-checked' );
				window.clearTimeout( usernameTimer );

				if ( ! $.trim( $username.val() ) ) {
					setUsernameStatus( '', '' );
					return;
				}

				setUsernameStatus( 'checking', window.mmsAdmin.checkingText );
				usernameTimer = window.setTimeout( checkUsername, 400 );
			} );

			$form.on( 'submit', function ( event ) {
				if ( '0' === $username.attr( 'data-mms-available' ) ) {
					event.preventDefault();
					$username.trigger( 'focus' );
				}
			} );

			if ( window.mmsAdmin ) {
				checkUsername();
			} else {
				setUsernameStatus( '', '' );
			}
		};

		$( '.mms-member-create-form, .mms-member-edit-form' ).each( function () {
			var $form = $( this );
			var userId = parseInt( $form.attr( 'data-mms-user-id' ), 10 );

			initUsernameCheck( $form, isNaN( userId ) ? 0 : userId );
		} );

		$( '.mms-member-password-form' ).each( function () {
			var $form = $( this );

			$form.find( '.mms-generate-member-password' ).on( 'click', function () {
				$form.find( 'input[name="new_password"]' ).val( randomPassword() ).trigger( 'focus' );
			} );
		} );

		var $bulkCompose = $( '.mms-bulk-compose' );

		if ( $bulkCompose.length && window.mmsAdmin ) {
			var $bulkSearch = $( '#mms-bulk-member-search' );
			var $bulkResults = $( '[data-mms-member-results]' );
			var $bulkSelected = $( '[data-mms-selected-ids]' );
			var $bulkCount = $( '[data-mms-audience-count]' );
			var $bulkExcluded = $( '[data-mms-audience-excluded]' );
			var $bulkAudienceLabel = $( '[data-mms-audience-label]' );
			var $bulkRecipientList = $( '[data-mms-recipient-list]' );
			var $bulkRecipientFilter = $( '#mms-bulk-recipient-filter' );
			var $bulkListNote = $( '[data-mms-list-note]' );
			var $bulkManualInput = $( '#mms-bulk-manual-email' );
			var $bulkManualChips = $( '[data-mms-manual-chips]' );
			var $bulkManualHidden = $( '[data-mms-manual-emails]' );
			var $bulkWizardMessage = $( '[data-mms-wizard-message]' );
			var $bulkMessage = $( '[data-mms-action-message]' );
			var $bulkPreview = $( '[data-mms-preview-modal]' );
			var $bulkFrame = $( '[data-mms-preview-frame]' );
			var bulkSelected = {};
			var bulkManual = [];
			var bulkRecipients = [];
			var bulkTimer = null;
			var bulkRequest = null;
			var bulkRequestVersion = 0;
			var bulkRecipientCount = 0;
			var bulkCurrentStep = 1;
			var bulkHighestStep = 1;
			var bulkCompleted = {};
			var bulkAudienceDirty = true;
			var bulkLoading = false;
			var bulkAdvancing = false;

			$.each( $bulkSelected.val().split( ',' ), function ( i, value ) {
				value = $.trim( value );
				if ( value ) {
					bulkSelected[ value ] = true;
				}
			} );

			var bulkParseManual = function ( value ) {
				if ( $.isArray( value ) ) {
					return value;
				}
				if ( typeof value !== 'string' || ! value ) {
					return [];
				}
				try {
					var parsed = JSON.parse( value );
					if ( $.isArray( parsed ) ) {
						return parsed;
					}
				} catch ( error ) {
					return value.split( /[\s,;]+/ );
				}
				return [];
			};

			bulkManual = bulkParseManual( $bulkManualHidden.val() ).map( function ( value ) {
				return $.trim( String( value ) );
			} ).filter( Boolean );

			var bulkEditorContent = function () {
				if ( window.tinymce && window.tinymce.get( 'mmsbulkbody' ) ) {
					return window.tinymce.get( 'mmsbulkbody' ).getContent();
				}
				return $bulkCompose.find( 'textarea[name="body"]' ).val() || '';
			};

			var bulkMode = function () {
				return $bulkCompose.find( 'input[name="audience[mode]"]:checked' ).val() || 'active';
			};

			var bulkPayload = function () {
				var statuses = [];
				$bulkCompose.find( 'input[name="audience[statuses][]"]:checked' ).each( function () {
					statuses.push( this.value );
				} );

				return {
					mode: bulkMode(),
					statuses: statuses,
					user_ids: Object.keys( bulkSelected ),
					search: $bulkSearch.val() || '',
					manual_emails: bulkManual
				};
			};

			var bulkSyncSelected = function () {
				$bulkSelected.val( Object.keys( bulkSelected ).join( ',' ) );
			};

			var bulkSyncManual = function () {
				$bulkManualHidden.val( JSON.stringify( bulkManual ) );
			};

			var bulkSetWizardMessage = function ( text, isError ) {
				$bulkWizardMessage.toggleClass( 'is-error', !! isError ).toggleClass( 'is-success', ! isError ).text( text || '' ).prop( 'hidden', ! text );
			};

			var bulkSetMessage = function ( text, isError ) {
				$bulkMessage.toggleClass( 'is-error', !! isError ).text( text || '' );
			};

			var bulkRenderManual = function () {
				$bulkManualChips.empty();
				$.each( bulkManual, function ( index, email ) {
					var $chip = $( '<span class="mms-bulk-manual-chip" />' );
					$chip.append( $( '<span />' ).text( email ) );
					$chip.append( $( '<button type="button" />' ).attr( 'data-mms-remove-manual-index', index ).attr( 'aria-label', 'Remove ' + email ).html( '&times;' ) );
					$bulkManualChips.append( $chip );
				} );
			};

			var bulkTogglePanels = function () {
				var mode = bulkMode();
				$( '[data-audience-panel="non_active"]' ).prop( 'hidden', 'non_active' !== mode );
				$( '[data-audience-panel="selected"]' ).prop( 'hidden', 'selected' !== mode );
			};

			var bulkInitials = function ( name, email ) {
				var source = name || email || '?';
				var parts = source.trim().split( /\s+/ ).filter( Boolean );
				if ( parts.length > 1 ) {
					return ( parts[0][0] + parts[parts.length - 1][0] ).toUpperCase();
				}
				return source.slice( 0, 2 ).toUpperCase();
			};

			var bulkStatusLabel = function ( status ) {
				var labels = {
					active: 'Active',
					expired: 'Expired',
					approved_unpaid: 'Payment pending',
					submitted: 'Submitted',
					under_review: 'Under review',
					need_info: 'Need info',
					rejected: 'Rejected',
					draft: 'Draft',
					manual: 'Manual'
				};
				return labels[ status ] || 'Member';
			};

			var bulkStatusTone = function ( status ) {
				if ( 'active' === status ) {
					return 'is-active';
				}
				if ( 'expired' === status || 'rejected' === status ) {
					return 'is-expired';
				}
				if ( 'manual' === status ) {
					return 'is-manual';
				}
				return 'is-under_review';
			};

			var bulkRenderRecipients = function () {
				var filter = $.trim( $bulkRecipientFilter.val() ).toLowerCase();
				var visible = bulkRecipients.filter( function ( recipient ) {
					if ( ! filter ) {
						return true;
					}
					return [ recipient.name, recipient.email, recipient.company_name, recipient.reference ].join( ' ' ).toLowerCase().indexOf( filter ) !== -1;
				} );

				$bulkRecipientList.empty();
				if ( ! visible.length ) {
					$bulkRecipientList.append( $( '<div class="mms-bulk-recipient-empty" />' ).text( bulkRecipients.length ? 'No recipients match this filter.' : 'No eligible recipients yet. Choose an audience or add an email address.' ) );
				}

				$.each( visible, function ( index, recipient ) {
					var $row = $( '<div class="mms-bulk-recipient-row" />' );
					var $avatar = $( '<span class="mms-bulk-recipient-avatar" />' ).text( bulkInitials( recipient.name, recipient.email ) );
					var $copy = $( '<span class="mms-bulk-recipient-copy" />' );
					var $name = $( '<strong />' ).text( recipient.name || recipient.email );
					var $email = $( '<span class="mms-bulk-recipient-email" />' ).text( recipient.email );
					var $meta = $( '<small />' ).text( [ recipient.company_name, recipient.reference ].filter( Boolean ).join( ' · ' ) );
					$copy.append( $name ).append( $email );
					if ( $meta.text() ) {
						$copy.append( $meta );
					}
					$row.append( $avatar ).append( $copy );
					$row.append( $( '<span class="mms-bulk-recipient-status" />' ).addClass( bulkStatusTone( recipient.status ) ).text( bulkStatusLabel( recipient.status ) ) );

					if ( recipient.is_manual ) {
						$row.append( $( '<button type="button" class="mms-bulk-recipient-remove" />' ).attr( 'data-mms-remove-recipient', recipient.email ).attr( 'aria-label', 'Remove ' + recipient.email ).html( '&times;' ) );
					} else if ( 'selected' === bulkMode() ) {
						$row.append( $( '<button type="button" class="mms-bulk-recipient-remove" />' ).attr( 'data-mms-remove-member', recipient.user_id ).attr( 'aria-label', 'Remove ' + recipient.name ).html( '&times;' ) );
					}
					$bulkRecipientList.append( $row );
				} );

				$bulkListNote.text( bulkRecipients.length ? 'Showing all ' + bulkRecipients.length.toLocaleString() + ' eligible recipient' + ( 1 === bulkRecipients.length ? '.' : 's.' ) : '' );
			};

			var bulkRenderMembers = function ( members, truncated ) {
				$bulkResults.empty();
				if ( ! members.length ) {
					$bulkResults.append( $( '<p class="mms-muted" />' ).text( 'No eligible member accounts match this search.' ) );
				}

				$.each( members, function ( i, member ) {
					var id = String( member.id );
					var $label = $( '<label class="mms-bulk-member-option" />' );
					var $input = $( '<input type="checkbox" />' ).val( id ).prop( 'checked', !! bulkSelected[ id ] );
					$input.on( 'change', function () {
						if ( this.checked ) {
							bulkSelected[ id ] = true;
						} else {
							delete bulkSelected[ id ];
						}
						bulkAudienceDirty = true;
						bulkSyncSelected();
						bulkScheduleAudience( false );
					} );

					var $copy = $( '<span />' );
					$copy.append( $( '<strong />' ).text( member.name + ( member.email ? ' — ' + member.email : '' ) ) );
					$copy.append( $( '<small />' ).text( [ member.company, member.reference, bulkStatusLabel( member.status ) ].filter( Boolean ).join( ' · ' ) ) );
					$label.append( $input ).append( $copy );
					$bulkResults.append( $label );
				} );

				if ( truncated ) {
					$bulkResults.append( $( '<p class="mms-muted" />' ).text( 'Only the first 100 matches are shown. Refine the search to narrow the list.' ) );
				}
			};

			var bulkLoadAudience = function ( renderMatches, done ) {
				window.clearTimeout( bulkTimer );
				if ( bulkRequest ) {
					bulkRequest.abort();
				}
				var requestVersion = ++bulkRequestVersion;
				bulkLoading = true;
				$bulkCount.text( '…' );
				$bulkAudienceLabel.text( 'Calculating eligible recipients…' );
				$bulkRecipientList.html( '<div class="mms-bulk-recipient-loading"><span class="dashicons dashicons-update spin" aria-hidden="true"></span>Building recipient list…</div>' );

				bulkRequest = $.post( window.mmsAdmin.ajaxUrl, {
					action: 'mms_bulk_audience',
					nonce: window.mmsAdmin.bulkEmailNonce,
					audience: bulkPayload()
				} ).done( function ( response ) {
					if ( requestVersion !== bulkRequestVersion || ! response ) {
						return;
					}
					if ( ! response.success || ! response.data ) {
						bulkLoading = false;
						bulkSetWizardMessage( response && response.data ? response.data.message : window.mmsAdmin.errorText, true );
						if ( typeof done === 'function' ) {
							done( false );
						}
						return;
					}
					bulkLoading = false;
					bulkAudienceDirty = false;
					bulkRecipientCount = parseInt( response.data.count, 10 ) || 0;
					bulkRecipients = response.data.recipients || [];
					$bulkCount.text( bulkRecipientCount.toLocaleString() );
					$bulkAudienceLabel.text( bulkRecipientCount.toLocaleString() + ' eligible recipient' + ( 1 === bulkRecipientCount ? '' : 's' ) + ' selected' );

					var excluded = response.data.excluded || {};
					var excludedParts = [];
					$.each( [ 'staff', 'invalid', 'duplicates' ], function ( i, key ) {
						if ( excluded[ key ] ) {
							excludedParts.push( excluded[ key ] + ' ' + key.replace( '_', ' ' ) );
						}
					} );
					$bulkExcluded.text( excludedParts.length ? 'Excluded: ' + excludedParts.join( ', ' ) : 'Staff, invalid and duplicate addresses are removed automatically.' );
					bulkRenderRecipients();
					if ( 'selected' === bulkMode() && renderMatches ) {
						bulkRenderMembers( response.data.members || [], !! response.data.truncated );
					}
					if ( typeof done === 'function' ) {
						done( true );
					}
				} ).fail( function ( xhr ) {
					if ( requestVersion !== bulkRequestVersion || 'abort' === xhr.statusText ) {
						return;
					}
					bulkLoading = false;
					bulkSetWizardMessage( window.mmsAdmin.errorText, true );
					bulkRenderRecipients();
					if ( typeof done === 'function' ) {
						done( false );
					}
				} );
			};

			var bulkScheduleAudience = function ( renderMatches ) {
				bulkAudienceDirty = true;
				window.clearTimeout( bulkTimer );
				bulkTimer = window.setTimeout( function () {
					bulkLoadAudience( renderMatches );
				}, 300 );
			};

			var bulkCommitManual = function () {
				var value = $.trim( $bulkManualInput.val() );
				if ( ! value ) {
					return true;
				}
				var emails = value.split( /[\s,;]+/ ).filter( Boolean );
				var invalid = emails.filter( function ( email ) {
					return ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email );
				} );
				if ( invalid.length ) {
					bulkSetWizardMessage( 'Enter valid email addresses: ' + invalid.join( ', ' ), true );
					return false;
				}

				var existing = {};
				bulkManual.forEach( function ( email ) {
					existing[ email.toLowerCase() ] = true;
				} );
				var added = false;
				emails.forEach( function ( email ) {
					var key = email.toLowerCase();
					if ( ! existing[ key ] ) {
						bulkManual.push( email );
						existing[ key ] = true;
						added = true;
					}
				} );
				$bulkManualInput.val( '' );
				bulkSyncManual();
				bulkRenderManual();
				if ( added ) {
					bulkAudienceDirty = true;
				}
				bulkSetWizardMessage( '' );
				return true;
			};

			var bulkUpdateReview = function () {
				$( '[data-mms-review-recipients]' ).text( bulkRecipientCount.toLocaleString() + ' recipient' + ( 1 === bulkRecipientCount ? '' : 's' ) );
				$( '[data-mms-review-subject]' ).text( $bulkCompose.find( '#mms-bulk-subject' ).val() || '—' );
				$( '[data-mms-review-sender]' ).text( $bulkCompose.find( '#mms-bulk-sender' ).val() || '—' );
				$( '[data-mms-review-reply-to]' ).text( $bulkCompose.find( '#mms-bulk-reply-to' ).val() || '—' );
			};

			var bulkShowStep = function ( step ) {
				bulkCurrentStep = step;
				bulkHighestStep = Math.max( bulkHighestStep, step );
				$bulkCompose.attr( 'data-mms-current-step', step );
				$( '[data-mms-step-panel]' ).each( function () {
					$( this ).prop( 'hidden', parseInt( $( this ).attr( 'data-mms-step-panel' ), 10 ) !== step );
				} );
				$( '[data-mms-step]' ).each( function () {
					var number = parseInt( $( this ).attr( 'data-mms-step' ), 10 );
					$( this ).closest( 'li' ).toggleClass( 'is-active', number === step ).toggleClass( 'is-complete', !! bulkCompleted[ number ] && number !== step );
					$( this ).prop( 'disabled', number > bulkHighestStep );
					if ( number === step ) {
						$( this ).attr( 'aria-current', 'step' );
					} else {
						$( this ).removeAttr( 'aria-current' );
					}
				} );
				bulkSetWizardMessage( '' );
				if ( 4 === step ) {
					bulkUpdateReview();
				}
			};

			var bulkValidateMessage = function () {
				var subject = $.trim( $bulkCompose.find( '#mms-bulk-subject' ).val() );
				var body = bulkEditorContent();
				var text = body.replace( /<[^>]*>/g, ' ' ).replace( /&nbsp;|&#160;/gi, ' ' ).trim();
				var hasMedia = /<(img|table|iframe|video|audio)\b/i.test( body );
				if ( ! subject || ( ! text && ! hasMedia ) ) {
					bulkSetWizardMessage( 'Enter a subject and message before continuing.', true );
					return false;
				}
				return true;
			};

			var bulkValidateStep = function ( step, done ) {
				if ( 1 === step ) {
					if ( ! bulkCommitManual() ) {
						done( false );
						return;
					}
					if ( bulkAudienceDirty || bulkLoading || ! bulkRecipientCount ) {
						bulkLoadAudience( false, function ( success ) {
							if ( success && bulkRecipientCount ) {
								done( true );
							} else {
								bulkSetWizardMessage( 'There are no eligible recipients. Adjust the audience or add an email address.', true );
								done( false );
							}
						} );
						return;
					}
					done( true );
					return;
				}
				if ( 2 === step ) {
					done( bulkValidateMessage() );
					return;
				}
				if ( 3 === step ) {
					var $sender = $bulkCompose.find( '#mms-bulk-sender' );
					var $replyTo = $bulkCompose.find( '#mms-bulk-reply-to' );
					if ( ! $sender[0].checkValidity() || ! $replyTo[0].checkValidity() ) {
						bulkSetWizardMessage( 'Enter valid sender and reply-to email addresses.', true );
						done( false );
						return;
					}
				}
				done( true );
			};

			var bulkGoToStep = function ( target ) {
				target = Math.max( 1, Math.min( 4, parseInt( target, 10 ) || 1 ) );
				if ( target === bulkCurrentStep || bulkAdvancing ) {
					return;
				}
				if ( target < bulkCurrentStep ) {
					bulkShowStep( target );
					return;
				}

				bulkAdvancing = true;
				var next = bulkCurrentStep;
				var finish = function () {
					bulkAdvancing = false;
				};
				var advance = function () {
					if ( next >= target ) {
						finish();
						return;
					}
					bulkValidateStep( next, function ( valid ) {
						if ( ! valid ) {
							finish();
							return;
						}
						bulkCompleted[ next ] = true;
						next++;
						bulkShowStep( next );
						advance();
					} );
				};
				advance();
			};

			var bulkDeliveryPayload = function () {
				return {
					sender_email: $bulkCompose.find( '#mms-bulk-sender' ).val(),
					reply_to_email: $bulkCompose.find( '#mms-bulk-reply-to' ).val()
				};
			};

			$bulkCompose.find( 'input[name="audience[mode]"]' ).on( 'change', function () {
				bulkTogglePanels();
				bulkScheduleAudience( true );
			} );
			$bulkCompose.find( 'input[name="audience[statuses][]"]' ).on( 'change', function () {
				bulkScheduleAudience( false );
			} );
			$bulkSearch.on( 'input', function () {
				bulkScheduleAudience( true );
			} );
			$bulkRecipientFilter.on( 'input', bulkRenderRecipients );
			$( '[data-mms-select-matches]' ).on( 'click', function () {
				var changed = false;
				$bulkResults.find( 'input[type="checkbox"]' ).each( function () {
					bulkSelected[ String( this.value ) ] = true;
					changed = true;
				} ).prop( 'checked', true );
				if ( changed ) {
					bulkAudienceDirty = true;
					bulkSyncSelected();
					bulkLoadAudience( false );
				}
			} );

			$( '[data-mms-add-manual]' ).on( 'click', function () {
				if ( bulkCommitManual() ) {
					bulkLoadAudience( false );
				}
			} );
			$bulkManualInput.on( 'keydown', function ( event ) {
				if ( 13 === event.which ) {
					event.preventDefault();
					$( '[data-mms-add-manual]' ).trigger( 'click' );
				}
			} );
			$bulkManualChips.on( 'click', '[data-mms-remove-manual-index]', function () {
				bulkManual.splice( parseInt( $( this ).attr( 'data-mms-remove-manual-index' ), 10 ), 1 );
				bulkSyncManual();
				bulkRenderManual();
				bulkScheduleAudience( false );
			} );
			$bulkRecipientList.on( 'click', '[data-mms-remove-recipient]', function () {
				var email = String( $( this ).attr( 'data-mms-remove-recipient' ) ).toLowerCase();
				bulkManual = bulkManual.filter( function ( value ) {
					return value.toLowerCase() !== email;
				} );
				bulkSyncManual();
				bulkRenderManual();
				bulkScheduleAudience( false );
			} );
			$bulkRecipientList.on( 'click', '[data-mms-remove-member]', function () {
				delete bulkSelected[ String( $( this ).attr( 'data-mms-remove-member' ) ) ];
				bulkSyncSelected();
				bulkScheduleAudience( true );
			} );

			$( '[data-mms-step]' ).on( 'click', function () {
				bulkGoToStep( $( this ).attr( 'data-mms-step' ) );
			} );
			$( '[data-mms-next]' ).on( 'click', function () {
				bulkGoToStep( $( this ).attr( 'data-mms-next' ) );
			} );
			$( '[data-mms-prev]' ).on( 'click', function () {
				bulkGoToStep( $( this ).attr( 'data-mms-prev' ) );
			} );

			$bulkCompose.find( '[data-mms-placeholder]' ).on( 'click', function () {
				var placeholder = $( this ).data( 'mms-placeholder' );
				if ( window.tinymce && window.tinymce.get( 'mmsbulkbody' ) ) {
					window.tinymce.get( 'mmsbulkbody' ).insertContent( placeholder );
					return;
				}
				var $textarea = $bulkCompose.find( 'textarea[name="body"]' );
				var start = $textarea[0].selectionStart;
				var end = $textarea[0].selectionEnd;
				var value = $textarea.val();
				$textarea.val( value.slice( 0, start ) + placeholder + value.slice( end ) ).trigger( 'focus' );
			} );

			$( '[data-mms-preview]' ).on( 'click', function () {
				var $button = $( this );
				var buttonHtml = $button.html();
				$button.prop( 'disabled', true );
				bulkSetMessage( '' );
				$.post( window.mmsAdmin.ajaxUrl, $.extend( {
					action: 'mms_bulk_preview',
					nonce: window.mmsAdmin.bulkEmailNonce,
					subject: $bulkCompose.find( '#mms-bulk-subject' ).val(),
					body: bulkEditorContent()
				}, bulkDeliveryPayload() ) ).done( function ( response ) {
					if ( response && response.success ) {
						$bulkFrame[0].srcdoc = response.data.body;
						$bulkPreview.prop( 'hidden', false );
					} else {
						bulkSetMessage( response && response.data ? response.data.message : window.mmsAdmin.errorText, true );
					}
				} ).fail( function ( xhr ) {
					var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : window.mmsAdmin.errorText;
					bulkSetMessage( message, true );
				} ).always( function () {
					$button.prop( 'disabled', false ).html( buttonHtml );
				} );
			} );

			$( '[data-mms-close-preview]' ).on( 'click', function () {
				$bulkPreview.prop( 'hidden', true );
			} );
			$bulkPreview.on( 'click', function ( event ) {
				if ( event.target === this ) {
					$( this ).prop( 'hidden', true );
				}
			} );
			$( document ).on( 'keydown', function ( event ) {
				if ( 27 === event.which && ! $bulkPreview.prop( 'hidden' ) ) {
					$bulkPreview.prop( 'hidden', true );
				}
			} );

			$( '[data-mms-test-send]' ).on( 'click', function () {
				var $button = $( this );
				var buttonHtml = $button.html();
				var recipient = $.trim( $( '#mms-bulk-test-email' ).val() );
				if ( ! recipient ) {
					bulkSetMessage( 'Enter a test recipient email.', true );
					return;
				}
				$button.prop( 'disabled', true );
				bulkSetMessage( '' );
				$.post( window.mmsAdmin.ajaxUrl, $.extend( {
					action: 'mms_bulk_test',
					nonce: window.mmsAdmin.bulkEmailNonce,
					subject: $bulkCompose.find( '#mms-bulk-subject' ).val(),
					body: bulkEditorContent(),
					recipient: recipient
				}, bulkDeliveryPayload() ) ).done( function ( response ) {
					if ( response && response.success ) {
						bulkSetMessage( response.data.message, false );
					} else {
						bulkSetMessage( response && response.data ? response.data.message : window.mmsAdmin.errorText, true );
					}
				} ).fail( function ( xhr ) {
					var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : window.mmsAdmin.errorText;
					bulkSetMessage( message, true );
				} ).always( function () {
					$button.prop( 'disabled', false ).html( buttonHtml );
				} );
			} );

			$bulkCompose.on( 'submit', function ( event ) {
				var submitter = event.originalEvent && event.originalEvent.submitter ? event.originalEvent.submitter : null;
				var intent = submitter ? submitter.value : '';
				if ( 'draft' === intent ) {
					if ( ! bulkValidateMessage() ) {
						event.preventDefault();
						bulkShowStep( 2 );
					}
					return;
				}
				if ( 'queue' !== intent ) {
					return;
				}
				event.preventDefault();
				var validateAll = function ( step, done ) {
					if ( step > 3 ) {
						done( true );
						return;
					}
					bulkValidateStep( step, function ( valid ) {
						if ( ! valid ) {
							done( false );
							return;
						}
						validateAll( step + 1, done );
					} );
				};
				validateAll( 1, function ( valid ) {
					if ( ! valid ) {
						return;
					}
					if ( ! window.confirm( 'Queue this campaign for ' + bulkRecipientCount.toLocaleString() + ' recipient' + ( 1 === bulkRecipientCount ? '' : 's' ) + '?' ) ) {
						return;
					}
					$bulkCompose.find( '[data-mms-submit-intent]' ).remove();
					$bulkCompose.append( $( '<input type="hidden" name="intent" value="queue" />' ).attr( 'data-mms-submit-intent', '1' ) );
					$bulkCompose[0].submit();
				} );
			} );

			bulkSyncManual();
			bulkRenderManual();
			bulkTogglePanels();
			bulkScheduleAudience( true );
		}
	} );
} )( jQuery );

( function ( $ ) {
	$( function () {
		var $all = $( '#mms-reminder-all' );
		if ( ! $all.length ) {
			return;
		}

		var $boxes = $( 'input[name="application_ids[]"]' );

		$all.on( 'change', function () {
			$boxes.each( function () {
				if ( ! this.disabled ) {
					this.checked = $all.prop( 'checked' );
				}
			} );
		} );

		$boxes.on( 'change', function () {
			var total  = $boxes.filter( ':enabled' ).length;
			var ticked = $boxes.filter( ':enabled:checked' ).length;
			$all.prop( 'checked', total > 0 && total === ticked );
			$all.prop( 'indeterminate', ticked > 0 && ticked < total );
		} );
	} );
} )( jQuery );
