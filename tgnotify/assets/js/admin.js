( function( $ ) {
    $( function() {
        var config = window.tgnotifyAdminConfig;
        var $settings = $( '#tgnotify-settings' );
        var settings = $settings[0];
        if ( ! settings || ! config ) { return; }
        var editors = {};
        var initial = new URLSearchParams( new FormData( settings ) ).toString();
        var submitting = false;
        function isDirty() {
            return new URLSearchParams( new FormData( settings ) ).toString() !== initial;
        }
        function beforeUnload( event ) {
            if ( ! submitting && isDirty() ) {
                event.preventDefault();
                event.returnValue = '';
            }
        }
        function updateState( $state, tone, icon, text ) {
            $state.removeClass( 'tgnotify-state--success tgnotify-state--warning tgnotify-state--error tgnotify-state--neutral' )
                .addClass( 'tgnotify-state--' + tone );
            $state.find( '.dashicons' ).attr( 'class', 'dashicons ' + ( icon || '' ) ).prop( 'hidden', ! icon );
            $state.find( '.tgnotify-state-text' ).text( text );
        }
        function updateSourceStates() {
            $settings.find( '[data-tgnotify-source]' ).each( function() {
                var $group = $( this );
                var $state = $group.find( '.tgnotify-source-state' );
                if ( $state.attr( 'data-available' ) !== '1' ) { return; }
                var $inputs = $group.find( 'input[type="checkbox"]' );
                var enabled = $inputs.filter( ':checked' ).length > 0;
                var pending = $inputs.toArray().some( function( input ) { return input.checked !== input.defaultChecked; } );
                var text = $state.attr( enabled ? 'data-enabled-label' : 'data-disabled-label' );
                if ( pending ) { text += ' — ' + $state.attr( 'data-pending-label' ); }
                var $summary = $settings.find( '[data-tgnotify-source-summary="' + $group.attr( 'data-tgnotify-source' ) + '"]' );
                updateState( $state.add( $summary ), pending ? 'warning' : ( enabled ? 'success' : 'neutral' ),
                    pending ? 'dashicons-warning' : ( enabled ? 'dashicons-yes-alt' : 'dashicons-minus' ), text );
            } );
        }
        function updateDirty() {
            var dirty = isDirty();
            var $saveState = $( '#tgnotify-save-state' );
            var saved = $saveState.attr( 'data-clean-state' ) === 'saved';
            updateState( $saveState, dirty ? 'warning' : ( saved ? 'success' : 'neutral' ),
                dirty ? 'dashicons-warning' : ( saved ? 'dashicons-yes-alt' : '' ),
                dirty ? config.dirty : ( $saveState.attr( 'data-clean-label' ) || config.clean ) );
            updateSourceStates();
            if ( dirty ) { window.addEventListener( 'beforeunload', beforeUnload ); }
            else { window.removeEventListener( 'beforeunload', beforeUnload ); }
        }
        var opener = new WeakMap();
        $( '.tgnotify-admin' ).on( 'click', '[data-tgnotify-open]', function() {
            var dialog = document.getElementById( this.dataset.tgnotifyOpen );
            if ( ! dialog || typeof dialog.showModal !== 'function' || dialog.open ) { return; }
            opener.set( dialog, this );
            dialog.showModal();
        } ).on( 'click', '[data-tgnotify-close]', function() {
            this.closest( 'dialog' ).close();
        } );
        $( '.tgnotify-modal' ).each( function() {
            // Require both the press and release to occur on the actual backdrop.
            // A drag beginning within a dialog must not accidentally dismiss it.
            var backdropPress = false;
            var backdropRelease = false;
            function onBackdrop( event ) {
                if ( event.target !== this ) { return false; }
                var rect = this.getBoundingClientRect();
                return event.clientX < rect.left || event.clientX >= rect.right ||
                    event.clientY < rect.top || event.clientY >= rect.bottom;
            }
            this.addEventListener( 'pointerdown', function( event ) {
                backdropPress = event.isPrimary && event.button === 0 && onBackdrop.call( this, event );
                backdropRelease = false;
            } );
            this.addEventListener( 'pointerup', function( event ) {
                backdropRelease = event.isPrimary && onBackdrop.call( this, event );
            } );
            this.addEventListener( 'pointercancel', function() {
                backdropPress = backdropRelease = false;
            } );
            this.addEventListener( 'click', function( event ) {
                var dismiss = backdropPress && backdropRelease && onBackdrop.call( this, event );
                backdropPress = backdropRelease = false;
                if ( dismiss && this.open ) { this.close(); }
            } );
            this.addEventListener( 'close', function() {
                backdropPress = backdropRelease = false;
                var trigger = opener.get( this );
                if ( trigger && trigger.isConnected ) { trigger.focus(); }
            } );
        } );
        function approveNavigation() {
            return ! isDirty() || window.confirm( config.discard );
        }
        $( '.tgnotify-action-form' ).on( 'submit', function( event ) {
            if ( ! approveNavigation() || ( this.classList.contains( 'tgnotify-clear-queue' ) && ! window.confirm( config.clearQueue ) ) ) {
                event.preventDefault();
                return;
            }
            submitting = true;
        } );
        $( '.tgnotify-update-status a' ).on( 'click', function( event ) {
            if ( this.target === '_blank' || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) { return; }
            if ( ! approveNavigation() ) { event.preventDefault(); return; }
            submitting = true;
        } );
        $( window ).on( 'pageshow', function() { submitting = false; updateDirty(); } );
        // Keep the persisted empty-default contract separate from the editable view.
        // Without JS, the original named textarea remains the ordinary Settings API control.
        var templates = {};
        var updatingTemplate = false;
        function currentFormat() { return $( '#tgnotify-parse-mode' ).val(); }
        function defaultText( id ) {
            var defaults = ( config.templateDefaults || {} )[ currentFormat() ] || {};
            return typeof defaults[id] === 'string' ? defaults[id].replace( /\r\n?/g, '\n' ) : null;
        }
        function displayTemplate( state, value ) {
            updatingTemplate = true;
            try {
                if ( editors[state.field.id] ) {
                    if ( editors[state.field.id].getValue() !== value ) { editors[state.field.id].setValue( value ); }
                    editors[state.field.id].save();
                } else { state.field.value = value; }
            } finally { updatingTemplate = false; }
        }
        function syncTemplate( state ) {
            var value = state.field.value;
            state.isDefault = value === '' || ( state.allowDefaultMatch && value === state.defaultText );
            state.hidden.value = state.isDefault ? '' : value;
        }
        function updateEditorLabels() {
            $( '.tgnotify-format-label' ).text( currentFormat() );
            Object.keys( templates ).forEach( function( id ) {
                var state = templates[id];
                var $kind = $( '[data-tgnotify-template-kind="' + id + '"]' );
                $kind.text( $kind.attr( state.isDefault ? 'data-default-label' : 'data-custom-label' ) ).prop( 'hidden', false );
                var editor = editors[id];
                if ( editor ) {
                    var mode = currentFormat() === 'MarkdownV2' ? 'markdown' : 'htmlmixed';
                    if ( editor.getOption( 'mode' ) !== mode ) { editor.setOption( 'mode', mode ); }
                }
            } );
            $( '[data-tgnotify-count]' ).each( function() {
                var field = document.getElementById( this.dataset.tgnotifyCount );
                this.textContent = field ? Array.from( field.value ).length : 0;
            } );
        }
        function finishTemplateEdit( state ) {
            if ( state.field.value === '' ) {
                state.allowDefaultMatch = true;
                state.isDefault = true;
                state.hidden.value = '';
                displayTemplate( state, state.defaultText );
                updateEditorLabels();
                updateDirty();
            }
        }
        $( '[data-tgnotify-template]' ).each( function() {
            var field = this;
            var text = defaultText( field.id );
            if ( text === null || ! field.name ) { return; }
            var hidden = document.createElement( 'input' );
            hidden.type = 'hidden';
            hidden.name = field.name;
            hidden.value = field.value;
            field.before( hidden );
            field.removeAttribute( 'name' );
            field.removeAttribute( 'placeholder' );
            var isDefault = field.value === '';
            var state = templates[field.id] = { field: field, hidden: hidden, defaultText: text,
                isDefault: isDefault, allowDefaultMatch: isDefault };
            if ( isDefault ) { displayTemplate( state, text ); }
            $( field ).on( 'input change', function() { syncTemplate( state ); } ).on( 'blur', function() {
                finishTemplateEdit( state );
            } );
        } );
        // Initial successful controls now contain the original stored values, not the previews.
        initial = new URLSearchParams( new FormData( settings ) ).toString();
        if ( config.codeEditor && window.wp && wp.codeEditor && typeof wp.codeEditor.initialize === 'function' ) {
            Object.keys( templates ).forEach( function( id ) {
                var state = templates[id];
                var options = $.extend( true, {}, config.codeEditor );
                options.codemirror.mode = currentFormat() === 'MarkdownV2' ? 'markdown' : 'htmlmixed';
                var instance = wp.codeEditor.initialize( $( state.field ), options );
                if ( ! instance || ! instance.codemirror ) { return; }
                var editor = editors[id] = instance.codemirror;
                editor.on( 'change', function() {
                    editor.save();
                    if ( updatingTemplate ) { return; }
                    syncTemplate( state );
                    updateEditorLabels();
                    updateDirty();
                } );
                editor.on( 'blur', function() { finishTemplateEdit( state ); } );
            } );
        }
        $( '#tgnotify-parse-mode' ).on( 'change', function() {
            Object.keys( templates ).forEach( function( id ) {
                var state = templates[id];
                var next = defaultText( id );
                if ( next === null ) { return; }
                state.defaultText = next;
                if ( state.isDefault ) { displayTemplate( state, next ); }
                // Do not reinterpret a saved/custom template, even if it equals the new default.
            } );
        } );
        $settings.on( 'input change', function() { updateDirty(); updateEditorLabels(); } );
        $settings.on( 'click', '[data-tgnotify-reset]', function() {
            if ( ! window.confirm( config.restore ) ) { return; }
            var id = this.dataset.tgnotifyReset;
            var state = templates[id];
            if ( ! state ) {
                $( document.getElementById( id ) ).val( '' ).trigger( 'input' ).focus();
                return;
            }
            state.isDefault = state.allowDefaultMatch = true;
            state.hidden.value = '';
            displayTemplate( state, state.defaultText );
            if ( editors[id] ) { editors[id].focus(); }
            else { state.field.focus(); }
            updateDirty();
            updateEditorLabels();
        } );
        $settings.on( 'click', '.tgnotify-copy-tag', function() {
            var $button = $( this );
            var $aside = $button.closest( 'aside' );
            var feedback = $aside.find( '.tgnotify-copy-feedback' );
            var previous = $aside.data( 'tgnotify-copy-request' ) || 0;
            var request = previous + 1;
            $aside.data( 'tgnotify-copy-request', request );
            $aside.find( '.tgnotify-copy-tag' ).removeClass( 'tgnotify-copy-confirmed' );
            function report( success ) {
                if ( $aside.data( 'tgnotify-copy-request' ) !== request ) { return; }
                feedback.text( success ? config.tagCopied : config.tagCopyFailed );
                if ( success ) { $button.addClass( 'tgnotify-copy-confirmed' ); }
            }
            if ( navigator.clipboard && typeof navigator.clipboard.writeText === 'function' ) {
                navigator.clipboard.writeText( this.dataset.tag ).then(
                    function() { report( true ); },
                    function() { report( false ); }
                );
            } else { report( false ); }
        } );
        updateEditorLabels();

        var $cf7Mode = $settings.find( 'input[name="tgnotify_cf7_enabled_forms[mode]"]' );
        function updateCf7Selection() {
            var selected = $cf7Mode.filter( ':checked' ).val() === 'selected';
            $( '#tgnotify-cf7-form-choices' ).prop( 'hidden', ! selected );
        }
        $cf7Mode.on( 'change', updateCf7Selection );
        if ( $cf7Mode.length ) { updateCf7Selection(); }

        var $cf7Form = $( '#tgnotify-cf7-test-form' );
        function updateCf7Tags() {
            var id = $cf7Form.val();
            $( '[data-tgnotify-cf7-tags]' ).each( function() {
                this.hidden = this.dataset.tgnotifyCf7Tags !== id;
            } );
        }
        $cf7Form.on( 'change', updateCf7Tags );
        if ( $cf7Form.length ) { updateCf7Tags(); }

        // Approximate only straightforward source. The transport/API owns validation.
        var $testText = $( '#tgnotify-test-text' );
        var $testFormat = $( '#tgnotify-test-format' );
        var $testControls = $( '#tgnotify-test-controls' );
        function estimateTestLength( source, format ) {
            var text;
            if ( format === 'HTML' ) {
                text = source.replace( /<br\s*\/?>/gi, '\n' ).replace( /<\/?(?:b|strong|i|em|u|code|pre)>/gi, '' );
                if ( /[<>]/.test( text ) || /&(?!(?:amp|lt|gt|quot);)/.test( text ) ) { return null; }
                text = text.replace( /&(amp|lt|gt|quot);/g, function( match, entity ) {
                    return { amp: '&', lt: '<', gt: '>', quot: '"' }[entity];
                } );
            } else {
                var complex = false;
                text = source.replace( /\\[\x01-\x7e]|[\x60\[\]()>#\\]|[*_~|]/g, function( token ) {
                    if ( token.length === 2 && token[0] === '\\' ) { return token.slice( 1 ); }
                    if ( '*_~|'.indexOf( token ) !== -1 ) { return ''; }
                    complex = true;
                    return '';
                } );
                if ( complex ) { return null; }
            }
            return Array.from( text.replace( /[\p{Cc}\p{Cf}]/gu, function( ch ) {
                return ch === '\n' ? ch : '';
            } ).trim() ).length;
        }
        function updateTestCount() {
            var source = $testText.val();
            var estimate = estimateTestLength( source, $testFormat.val() );
            var $estimate = $( '#tgnotify-test-estimate' );
            $( '#tgnotify-test-source-count' ).text( Array.from( source ).length );
            $estimate.text( estimate === null ? $estimate.attr( 'data-unknown' ) : estimate + ' / 4096' );
            $( '#tgnotify-test-over-limit' ).prop( 'hidden', estimate === null || estimate <= 4096 );
        }
        if ( $testText.length && $testFormat.length ) {
            $testText.on( 'input change', updateTestCount );
            $testFormat.on( 'change', updateTestCount );
            $testControls.on( 'click', '[data-tgnotify-test-example]', function() {
                var example = this.dataset.tgnotifyTestExample;
                var text = '';
                if ( example === 'html' ) {
                    $testFormat.val( 'HTML' );
                    text = '<b>Bold</b>\n<i>Italic</i>\nA &amp; B';
                } else if ( example === 'markdown' ) {
                    $testFormat.val( 'MarkdownV2' );
                    text = '*Bold*\n_Italic_\nA\\_B\\!';
                } else if ( example === 'unicode' ) {
                    text = 'Unicode: Кириллица · 日本語 · 😀\nSecond line';
                } else if ( example !== 'clear' ) { return; }
                $testText.val( text ).focus();
                updateTestCount();
            } ).on( 'click', '[data-tgnotify-test-length]', function() {
                var length = Number( this.dataset.tgnotifyTestLength );
                if ( [ 4095, 4096, 4097 ].indexOf( length ) === -1 ) { return; }
                $testText.val( 'a'.repeat( length ) ).focus();
                updateTestCount();
            } );
            $testControls.prop( 'hidden', false );
            updateTestCount();
        }

        var $token = $( '#tgnotify-bot-token' );
        var $tokenToggle = $( '#tgnotify-token-toggle' );
        var $tokenCopy = $( '#tgnotify-token-copy' );
        var $tokenFeedback = $( '#tgnotify-token-feedback' );
        if ( $token.length && ! $token.prop( 'disabled' ) && $tokenToggle.length ) {
            var showToken = window.tgnotifyAdminConfig.showToken;
            var hideToken = window.tgnotifyAdminConfig.hideToken;
            var copied = window.tgnotifyAdminConfig.copied;
            var copyFailed = window.tgnotifyAdminConfig.copyFailed;
            var emptyToken = window.tgnotifyAdminConfig.emptyToken;
            $tokenToggle.add( $tokenCopy ).prop( 'hidden', false );
            $tokenToggle.on( 'click', function() {
                var show = $token.attr( 'type' ) === 'password';
                $token.attr( 'type', show ? 'text' : 'password' );
                $tokenToggle.attr( { 'aria-pressed': show ? 'true' : 'false', 'aria-label': show ? hideToken : showToken,
                    'title': show ? hideToken : showToken } ).find( '.dashicons' )
                    .toggleClass( 'dashicons-visibility', ! show ).toggleClass( 'dashicons-hidden', show );
                $tokenFeedback.text( '' );
            } );
            $tokenCopy.on( 'click', function() {
                var value = $token.val() || '';
                if ( ! value ) { $tokenFeedback.text( emptyToken ); return; }
                if ( navigator.clipboard && typeof navigator.clipboard.writeText === 'function' ) {
                    navigator.clipboard.writeText( value ).then(
                        function() { $tokenFeedback.text( copied ); },
                        function() { $tokenFeedback.text( copyFailed ); }
                    );
                } else {
                    $tokenFeedback.text( copyFailed );
                }
            } );
            $token.on( 'input', function() { $tokenFeedback.text( '' ); } );
        }

        var $recipientList = $( '#tgnotify-chat-recipient-list' );
        var $feedback = $( '#tgnotify-chat-ids-feedback' );
        var recipientOptionName = window.tgnotifyAdminConfig.recipientOptionName;
        var deleteMessage = window.tgnotifyAdminConfig.deleteMessage;
        var invalidMessage = window.tgnotifyAdminConfig.invalidMessage;

        var chatIdPlaceholder = window.tgnotifyAdminConfig.chatIdPlaceholder;
        var labelPlaceholder = window.tgnotifyAdminConfig.labelPlaceholder;
        var removeLabel = window.tgnotifyAdminConfig.removeLabel;

        function createRecipientRow( id, label ) {
            var index = parseInt( $recipientList.attr( 'data-next-index' ), 10 ) || 0;
            $recipientList.attr( 'data-next-index', index + 1 );
            var prefix = recipientOptionName + '[' + index + ']';
            var $row = $( '<div>' ).addClass( 'tgnotify-chat-recipient-row' );
            var $id = $( '<input>' ).attr( {
                type: 'text', name: prefix + '[id]', placeholder: chatIdPlaceholder, autocomplete: 'off'
            } ).addClass( 'regular-text tgnotify-chat-id' ).val( id );
            var $label = $( '<input>' ).attr( {
                type: 'text', name: prefix + '[label]', placeholder: labelPlaceholder
            } ).addClass( 'regular-text tgnotify-chat-label' ).val( label );
            var $idField = $( '<label>' ).addClass( 'tgnotify-recipient-id' ).append(
                $( '<span>' ).addClass( 'tgnotify-field-caption' ).text( chatIdPlaceholder ), $id );
            var $labelField = $( '<label>' ).addClass( 'tgnotify-recipient-label' ).append(
                $( '<span>' ).addClass( 'tgnotify-field-caption' ).text( config.description ), $label );
            $row.append( $idField, $labelField );
            [ [ 'wc', 'WooCommerce' ], [ 'cf7', 'CF7' ] ].forEach( function( source ) {
                var $checkbox = $( '<input>' ).attr( {
                    type: 'checkbox', name: prefix + '[' + source[0] + ']', value: '1'
                } ).prop( 'checked', true );
                $row.append( $( '<label>' ).addClass( 'tgnotify-recipient-source' )
                    .append( $checkbox, $( '<span>' ).addClass( 'tgnotify-field-caption' ).text( source[1] ) ) );
            } );
            var $remove = $( '<button>' ).attr( 'type', 'button' )
                .addClass( 'button button-link-delete tgnotify-remove-recipient' ).text( removeLabel );
            return $row.append( $remove );
        }

        function isValidChatId( value ) {
            return /^-?\d+$/.test( value ) || /^@[A-Za-z0-9_]{5,}$/.test( value );
        }

        function validateRecipientRows() {
            var invalid = [];

            $recipientList.find( '.tgnotify-chat-id' ).each( function() {
                var $field = $( this );
                var value = ( $field.val() || '' ).trim();

                if ( value === '' ) {
                    $field.removeClass( 'tgnotify-invalid' );
                    return;
                }

                if ( ! isValidChatId( value ) ) {
                    invalid.push( value );
                    $field.addClass( 'tgnotify-invalid' );
                } else {
                    $field.removeClass( 'tgnotify-invalid' );
                }
            } );

            if ( invalid.length ) {
                $feedback.show().find( 'p' ).text(
                    invalidMessage + ' ' + invalid.join( ', ' )
                );
                return false;
            }

            $feedback.hide().find( 'p' ).text( '' );
            return true;
        }

        $( '#tgnotify-add-recipient' ).on( 'click', function() {
            $recipientList.append( createRecipientRow( '', '' ) );
            $recipientList.find( '.tgnotify-chat-id' ).last().focus();
            updateDirty();
        } );

        $recipientList.on( 'click', '.tgnotify-remove-recipient', function() {
            if ( ! window.confirm( deleteMessage ) ) {
                return;
            }

            $( this ).closest( '.tgnotify-chat-recipient-row' ).remove();

            if ( ! $recipientList.children().length ) {
                $recipientList.append( createRecipientRow( '', '' ) );
            }

            validateRecipientRows();
            updateDirty();
        } );

        $( '#tgnotify-import-recipients' ).on( 'click', function() {
            var raw = $( '#tgnotify-chat-bulk' ).val() || '';
            var parts = raw.split( /[\r\n,;]+/ );
            var existing = {};

            $recipientList.find( '.tgnotify-chat-id' ).each( function() {
                var value = ( $( this ).val() || '' ).trim();
                if ( value ) {
                    existing[ value ] = true;
                }
            } );

            parts.forEach( function( item ) {
                item = item.trim();
                if ( ! item ) {
                    return;
                }

                var pair = item.split( '|' );
                var id = ( pair.shift() || '' ).trim();
                var label = pair.join( '|' ).trim();

                if ( ! id || existing[ id ] ) {
                    return;
                }

                var $emptyRow = $recipientList.find( '.tgnotify-chat-recipient-row' ).filter( function() {
                    return ( $( this ).find( '.tgnotify-chat-id' ).val() || '' ).trim() === '';
                } ).first();

                if ( $emptyRow.length ) {
                    $emptyRow.find( '.tgnotify-chat-id' ).val( id );
                    $emptyRow.find( '.tgnotify-chat-label' ).val( label );
                    $emptyRow.find( '.tgnotify-recipient-source input' ).prop( 'checked', true );
                } else {
                    $recipientList.append( createRecipientRow( id, label ) );
                }

                existing[ id ] = true;
            } );

            $( '#tgnotify-chat-bulk' ).val( '' );
            this.closest( 'dialog' ).close();
            validateRecipientRows();
            updateDirty();
        } );

        $recipientList.on( 'input blur', '.tgnotify-chat-id', validateRecipientRows );

        $settings.on( 'submit', function( event ) {
            if ( ! validateRecipientRows() ) {
                event.preventDefault();
                $recipientList.find( '.tgnotify-invalid' ).first().focus();
                return;
            }
            submitting = true;
        } );

        validateRecipientRows();
    } );
} )( window.jQuery );
