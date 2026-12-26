( function () {
	'use strict';

	function armInlineConfirm( trigger ) {
		if ( '1' === trigger.dataset.weiConfirmArmed ) {
			delete trigger.dataset.weiConfirmArmed;
			if ( trigger.dataset.weiConfirmOriginal ) {
				trigger.textContent = trigger.dataset.weiConfirmOriginal;
				delete trigger.dataset.weiConfirmOriginal;
			}
			return true;
		}
		trigger.dataset.weiConfirmArmed = '1';
		trigger.dataset.weiConfirmOriginal = trigger.textContent || '';
		var promptText = trigger.dataset.weiConfirm || '';
		trigger.textContent = promptText ? ( '再次点击确认：' + promptText ) : '再次点击确认执行';
		trigger.setAttribute( 'aria-live', 'polite' );
		window.setTimeout( function () {
			if ( '1' === trigger.dataset.weiConfirmArmed ) {
				delete trigger.dataset.weiConfirmArmed;
				if ( trigger.dataset.weiConfirmOriginal ) {
					trigger.textContent = trigger.dataset.weiConfirmOriginal;
					delete trigger.dataset.weiConfirmOriginal;
				}
			}
		}, 6000 );
		return false;
	}

	document.addEventListener( 'click', function ( event ) {
		var trigger = event.target.closest( '[data-wei-confirm]' );
		if ( ! trigger ) {
			return;
		}
		if ( trigger.hasAttribute( 'data-wenpai-confirm' ) ) {
			return;
		}
		if ( ! armInlineConfirm( trigger ) ) {
			event.preventDefault();
		} else if ( trigger.form ) {
			trigger.form.dataset.weiConfirmed = '1';
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var trigger = event.submitter || document.activeElement;
		if ( '1' === form.dataset.weiConfirmed ) {
			delete form.dataset.weiConfirmed;
			return;
		}
		if ( trigger && trigger.matches( '[data-wei-confirm]' ) && ! trigger.hasAttribute( 'data-wenpai-confirm' ) ) {
			if ( ! armInlineConfirm( trigger ) ) {
				event.preventDefault();
			}
		}
	} );

	document.querySelectorAll( '[data-wei-dirty]' ).forEach( function ( form ) {
		var submit = form.querySelector( 'button[type="submit"], input[type="submit"]' );
		var message = form.querySelector( '[data-wei-dirty-message]' );
		var dirty = false;

		form.addEventListener( 'change', function () {
			dirty = true;
			if ( submit ) {
				submit.disabled = false;
			}
			if ( message && window.WeiAlipayDesign ) {
				message.textContent = window.WeiAlipayDesign.unsavedChanges;
			}
		} );

		form.addEventListener( 'submit', function () {
			dirty = false;
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( dirty ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	} );
}() );
