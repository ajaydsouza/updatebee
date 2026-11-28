/**
 * Advanced card and drawer for hiding admin screens.
 */
import { ToggleControl } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { cog } from '@wordpress/icons';
import { Button, Card, Drawer, IconButton } from '@wordpress/ui';
import sendCommand from '../../../utils/SendCommand';
import type { SnackbarType } from './AdvancedFooter';

type HideFeaturesDrawerProps = {
	disabled: boolean;
	savedFeatures: string[];
	onSavingChange: ( isSaving: boolean ) => void;
	onSnackbar: ( message: string, type: SnackbarType ) => void;
};

type HiddenFeaturesPayload = {
	message?: string;
	hidden_features?: string[];
};

const HIDDEN_FEATURE_OPTIONS = [
	{
		key: 'upcoming',
		label: __( 'Hide Upcoming', 'updatebee' ),
		name: __( 'Upcoming', 'updatebee' ),
	},
	{
		key: 'webhooks',
		label: __( 'Hide Webhooks', 'updatebee' ),
		name: __( 'Webhooks', 'updatebee' ),
	},
	{
		key: 'translations',
		label: __( 'Hide Translations', 'updatebee' ),
		name: __( 'Translations', 'updatebee' ),
	},
	{
		key: 'emails',
		label: __( 'Hide Emails', 'updatebee' ),
		name: __( 'Emails', 'updatebee' ),
	},
	{
		key: 'scheduling',
		label: __( 'Hide Scheduling', 'updatebee' ),
		name: __( 'Scheduling', 'updatebee' ),
	},
	{
		key: 'tools',
		label: __( 'Hide Tools', 'updatebee' ),
		name: __( 'Tools', 'updatebee' ),
	},
] as const;

/**
 * Summary of screens that are currently hidden.
 *
 * @param features Saved feature keys.
 * @return Summary text, or an empty string when nothing is hidden.
 */
const formatHiddenSummary = ( features: readonly string[] ): string => {
	const names = HIDDEN_FEATURE_OPTIONS.filter( ( feature ) =>
		features.includes( feature.key )
	).map( ( feature ) => feature.name );

	if ( 0 === names.length ) {
		return '';
	}

	return sprintf(
		/* translators: %s: comma-separated list of hidden screens. */
		__( 'Hidden: %s.', 'updatebee' ),
		names.join( ', ' )
	);
};

/**
 * Hide Features card with a gear that opens the settings drawer.
 *
 * @param props Saved features and save callbacks.
 */
const HideFeaturesDrawer = ( props: HideFeaturesDrawerProps ) => {
	const { disabled, savedFeatures, onSavingChange, onSnackbar } = props;
	const [ isOpen, setIsOpen ] = useState( false );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ draftFeatures, setDraftFeatures ] = useState< string[] >( () => [
		...savedFeatures,
	] );
	const hiddenSummary = formatHiddenSummary( savedFeatures );

	/**
	 * Revert drawer drafts to the last saved values.
	 */
	const resetDraft = useCallback( () => {
		setDraftFeatures( [ ...savedFeatures ] );
	}, [ savedFeatures ] );

	/**
	 * Open or close the drawer and revert unsaved edits.
	 *
	 * @param nextOpen Next open state.
	 */
	const handleOpenChange = useCallback(
		( nextOpen: boolean ) => {
			if ( isSaving ) {
				return;
			}

			setIsOpen( nextOpen );
			if ( ! nextOpen ) {
				resetDraft();
			}
		},
		[ isSaving, resetDraft ]
	);

	/**
	 * Add or remove a feature from the draft list.
	 *
	 * @param key     Feature key.
	 * @param checked Whether the feature should be hidden.
	 */
	const toggleFeature = ( key: string, checked: boolean ) => {
		setDraftFeatures( ( current ) =>
			checked
				? [ ...current.filter( ( item ) => item !== key ), key ]
				: current.filter( ( item ) => item !== key )
		);
	};

	/**
	 * Persist hidden admin features.
	 */
	const handleSave = useCallback( () => {
		if ( isSaving || disabled ) {
			return;
		}

		setIsSaving( true );
		onSavingChange( true );

		sendCommand< HiddenFeaturesPayload >(
			'updatebee_save_advanced_settings',
			{
				nonce: updatebeeAdvanced.saveNonce,
				hidden_features: JSON.stringify( draftFeatures ),
			}
		)
			.then( () => {
				window.location.reload();
			} )
			.catch( () => {
				onSnackbar(
					__( 'Features to hide could not be saved.', 'updatebee' ),
					'error'
				);
			} )
			.finally( () => {
				setIsSaving( false );
				onSavingChange( false );
			} );
	}, [ disabled, draftFeatures, isSaving, onSavingChange, onSnackbar ] );

	return (
		<Drawer.Root
			open={ isOpen }
			onOpenChange={ handleOpenChange }
			swipeDirection="right"
			disablePointerDismissal={ true }
		>
			<Card.Root className="updatebee-advanced-card">
				<Card.Header>
					<div className="updatebee-advanced-card-header">
						<Card.Title>
							{ __( 'Hide Features', 'updatebee' ) }
						</Card.Title>
						<div className="updatebee-advanced-keywords-controls">
							<IconButton
								variant="outline"
								icon={ cog }
								label={ __( 'Hide features', 'updatebee' ) }
								disabled={ disabled || isSaving }
								onClick={ () => {
									if ( ! isSaving && ! disabled ) {
										resetDraft();
										setIsOpen( true );
									}
								} }
							/>
						</div>
					</div>
				</Card.Header>
				<Card.Content className="updatebee-advanced-card-content">
					<p className="updatebee-advanced-card-description">
						{ __(
							'Choose which screens and cards to hide from the UpdateBee admin area. Settings, Logs, Plugins, Themes, and Advanced are always available.',
							'updatebee'
						) }
					</p>
					{ '' !== hiddenSummary && (
						<p className="updatebee-advanced-keywords-preview">
							{ hiddenSummary }
						</p>
					) }
				</Card.Content>
			</Card.Root>
			<Drawer.Popup
				size="medium"
				portal={
					<Drawer.Portal className="updatebee-advanced-hide-features-drawer-portal" />
				}
			>
				<Drawer.Header>
					<Drawer.Title>
						{ __( 'Hide Features', 'updatebee' ) }
					</Drawer.Title>
				</Drawer.Header>
				<Drawer.Content>
					<Drawer.Description>
						{ __(
							'Choose which screens and cards to hide from the UpdateBee admin area. Settings, Logs, Plugins, Themes, and Advanced are always available.',
							'updatebee'
						) }
					</Drawer.Description>
					<div className="updatebee-advanced-keywords-fields">
						{ HIDDEN_FEATURE_OPTIONS.map( ( feature ) => (
							<ToggleControl
								key={ feature.key }
								label={ feature.label }
								checked={ draftFeatures.includes(
									feature.key
								) }
								disabled={ isSaving }
								onChange={ ( checked: boolean ) => {
									toggleFeature( feature.key, checked );
								} }
							/>
						) ) }
					</div>
				</Drawer.Content>
				<Drawer.Footer className="updatebee-advanced-keywords-footer">
					<Drawer.Action variant="outline" disabled={ isSaving }>
						{ __( 'Cancel', 'updatebee' ) }
					</Drawer.Action>
					<Button
						variant="solid"
						disabled={ isSaving || disabled }
						loading={ isSaving }
						loadingAnnouncement={ __(
							'Saving hidden features…',
							'updatebee'
						) }
						onClick={ handleSave }
					>
						{ __( 'Save features', 'updatebee' ) }
					</Button>
				</Drawer.Footer>
			</Drawer.Popup>
		</Drawer.Root>
	);
};

export default HideFeaturesDrawer;
