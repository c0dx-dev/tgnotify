( function( $ ) {
    $( function() {
        var $modal = $( '#tgnotify-about-modal' );
        var $openBtn = $( '#tgnotify-about-open' );

        function closeModal() {
            $modal.hide();
            $openBtn.attr( 'aria-expanded', 'false' ).focus();
            $( document.body ).removeClass( 'modal-open' );
        }

        $openBtn.on( 'click', function() {
            $modal.show();
            $openBtn.attr( 'aria-expanded', 'true' );
            $( document.body ).addClass( 'modal-open' );
            $modal.find( '.tgnotify-modal__dialog' ).focus();
        } );

        $modal.on( 'click', '[data-dismiss="modal"]', function() {
            closeModal();
        } );

        $( document ).on( 'keyup', function( event ) {
            if ( event.key === 'Escape' && $modal.is( ':visible' ) ) {
                closeModal();
            }
        } );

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
                $tokenToggle.attr( 'aria-pressed', show ? 'true' : 'false' ).text( show ? hideToken : showToken );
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
            var $sources = $( '<span>' ).addClass( 'tgnotify-recipient-sources' );
            [ [ 'wc', 'WooCommerce' ], [ 'cf7', 'CF7' ] ].forEach( function( source ) {
                var $checkbox = $( '<input>' ).attr( {
                    type: 'checkbox', name: prefix + '[' + source[0] + ']', value: '1'
                } ).prop( 'checked', true );
                $sources.append( $( '<label>' ).append( $checkbox ).append( document.createTextNode( ' ' + source[1] ) ) );
            } );
            var $remove = $( '<button>' ).attr( 'type', 'button' )
                .addClass( 'button button-link-delete tgnotify-remove-recipient' ).text( removeLabel );
            return $row.append( $id, $label, $sources, $remove );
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
                    $emptyRow.find( '.tgnotify-recipient-sources input' ).prop( 'checked', true );
                } else {
                    $recipientList.append( createRecipientRow( id, label ) );
                }

                existing[ id ] = true;
            } );

            $( '#tgnotify-chat-bulk' ).val( '' );
            validateRecipientRows();
        } );

        $recipientList.on( 'input blur', '.tgnotify-chat-id', validateRecipientRows );

        $( 'form[action="options.php"]' ).on( 'submit', function( event ) {
            if ( ! validateRecipientRows() ) {
                event.preventDefault();
                $recipientList.find( '.tgnotify-invalid' ).first().focus();
            }
        } );

        validateRecipientRows();
    } );
} )( window.jQuery );
