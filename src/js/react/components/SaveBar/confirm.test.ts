import { act, createElement } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SaveBar from './index';

vi.mock( '@wordpress/components', () => ( {
	Button: ( { children, text, ...props }: any ) =>
		createElement( 'button', props, children || text ),
	Modal: ( { title, children }: any ) =>
		createElement(
			'div',
			{ role: 'dialog', 'aria-label': title },
			children
		),
} ) );

describe( 'SaveBar confirmations', () => {
	let container: HTMLDivElement;
	let root: Root;
	const discard = vi.fn();
	const reset = vi.fn();

	const click = async ( text: string ) => {
		const button = Array.from( document.querySelectorAll( 'button' ) ).find(
			( element ) => element.textContent?.trim() === text
		);
		expect( button ).toBeDefined();
		await act( async () => button?.click() );
	};

	beforeEach( async () => {
		Object.assign( globalThis, { IS_REACT_ACT_ENVIRONMENT: true } );
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		await act( async () => {
			root.render(
				createElement( SaveBar, {
					onDiscardChanges: discard,
					onReset: reset,
					onSave: vi.fn(),
					isSaving: false,
					isResetting: false,
					isDirtyFields: true,
					hasErrors: false,
				} )
			);
		} );
	} );

	afterEach( async () => {
		await act( async () => root.unmount() );
		container.remove();
		vi.clearAllMocks();
	} );

	it( 'cancels and confirms discarding changes', async () => {
		await click( 'Discard Changes' );
		expect( document.querySelector( '[role="dialog"]' ) ).not.toBeNull();
		await click( 'Cancel' );
		expect( discard ).not.toHaveBeenCalled();
		await click( 'Discard Changes' );
		await click( 'Discard changes' );
		expect( discard ).toHaveBeenCalledOnce();
	} );

	it( 'confirms resetting settings', async () => {
		await click( 'Reset to Defaults' );
		await click( 'Reset settings' );
		expect( reset ).toHaveBeenCalledOnce();
	} );
} );
