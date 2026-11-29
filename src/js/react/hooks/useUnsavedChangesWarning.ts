/**
 * Browser warning for unsaved form changes.
 */
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Ask the browser to warn before leaving while a form has unsaved changes.
 *
 * The listener is removed when the form is clean again.
 *
 * @param isDirty Whether the form differs from its saved values.
 */
const useUnsavedChangesWarning = ( isDirty: boolean ): void => {
	useEffect( () => {
		if ( ! isDirty ) {
			return;
		}

		const onBeforeUnload = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
			event.returnValue = __(
				'The changes you made will be lost if you navigate away from this page.',
				'updatebee'
			);
		};

		window.addEventListener( 'beforeunload', onBeforeUnload );

		return () => {
			window.removeEventListener( 'beforeunload', onBeforeUnload );
		};
	}, [ isDirty ] );
};

export default useUnsavedChangesWarning;
