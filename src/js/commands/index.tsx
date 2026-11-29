/**
 * Admin command palette actions for refreshing, forcing, and delaying updates.
 */
import '../../scss/commands.scss';
import { ReactSpinner1 } from '@mediaron/react-spinners';
import { useCommand } from '@wordpress/commands';
import { Modal } from '@wordpress/components';
import {
	createRoot,
	StrictMode,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import DelayUpdatesModal from '../react/components/DelayUpdatesModal';
import ForceUpdatesModal from '../react/components/ForceUpdatesModal';
import FloatingNotice from '../react/components/FloatingNotice';
import sendCommand, { type SendCommandData } from '../utils/SendCommand';

const DELAY_SAVED_EVENT = 'updatebee-delay-saved';

const UpdateIcon = () => {
	return (
		<svg
			xmlns="http://www.w3.org/2000/svg"
			x="0px"
			y="0px"
			width="24px"
			height="24px"
			viewBox="0 0 26 26"
		>
			<path d="M 12 0 L 12 2.25 C 6.503906 2.761719 2.1875 7.371094 2.1875 13 C 2.1875 15.933594 3.351563 18.582031 5.25 20.53125 L 7.96875 18.09375 C 6.660156 16.792969 5.84375 14.988281 5.84375 13 C 5.84375 9.390625 8.523438 6.398438 12 5.90625 L 12 8 L 18.40625 4 Z M 20.75 5.46875 L 18.0625 7.90625 C 19.371094 9.207031 20.15625 11.015625 20.15625 13 C 20.15625 16.613281 17.480469 19.574219 14 20.0625 L 14 18 L 7.59375 22 L 14 26 L 14 23.75 C 19.496094 23.238281 23.8125 18.628906 23.8125 13 C 23.8125 10.066406 22.648438 7.417969 20.75 5.46875 Z"></path>
		</svg>
	);
};

const COMMAND_KEYWORDS = [ 'updatebee', 'plugins', 'themes', 'core' ];

type MessagePayload = {
	message?: string;
	status?: 'completed' | 'no_updates' | 'blocked' | 'running';
};

type DelaySavedPayload = {
	message?: string;
	delay_updates?: number;
};

/**
 * Normalize a delay-days value.
 *
 * @param value Incoming days value.
 * @return Non-negative integer days.
 */
const normalizeDays = ( value: unknown ): number => {
	const days = Number( value );
	if ( Number.isFinite( days ) && days >= 0 ) {
		return Math.floor( days );
	}

	return 0;
};

type NoticeState = {
	isVisible: boolean;
	message: string;
	type: 'success' | 'error' | 'warning' | 'info';
	id: number;
};

type PaletteAction = {
	action: string;
	nonce: string;
	progressLabel: string;
	fallbackMessage: string;
	errorMessage: string;
	close?: () => void;
	data?: SendCommandData;
};

const INITIAL_NOTICE: NoticeState = {
	isVisible: false,
	message: '',
	type: 'success',
	id: 0,
};

const getForceUpdatesNoticeType = (
	status?: MessagePayload[ 'status' ]
): NoticeState[ 'type' ] => {
	if ( 'blocked' === status || 'running' === status ) {
		return 'warning';
	}

	return 'no_updates' === status ? 'info' : 'success';
};

/**
 * Register update commands, show progress, then a notice.
 *
 * @return Progress modal and notice.
 */
const UpdateCommands = () => {
	const [ notice, setNotice ] = useState< NoticeState >( INITIAL_NOTICE );
	const [ progressLabel, setProgressLabel ] = useState< string | null >(
		null
	);
	const [ forceUpdatesOpen, setForceUpdatesOpen ] = useState( false );
	const [ delayUpdates, setDelayUpdates ] = useState( () =>
		normalizeDays( updatebeeCommands.delayUpdates )
	);
	const [ delayModalOpen, setDelayModalOpen ] = useState( false );
	const [ isSavingDelay, setIsSavingDelay ] = useState( false );
	const [ delayError, setDelayError ] = useState( '' );
	const isRunning = useRef( false );
	const isSavingDelayRef = useRef( false );

	const showNotice = useCallback(
		( message: string, type: NoticeState[ 'type' ] ) => {
			setNotice( ( current ) => ( {
				isVisible: true,
				message,
				type,
				id: current.id + 1,
			} ) );
		},
		[]
	);

	const handleClose = useCallback( () => {
		setNotice( ( current ) => ( {
			...current,
			isVisible: false,
		} ) );
	}, [] );

	useEffect( () => {
		const onDelaySaved = ( event: Event ) => {
			if ( ! ( event instanceof CustomEvent ) ) {
				return;
			}

			const detail = event.detail as DelaySavedPayload | null;
			if ( ! detail || 'object' !== typeof detail ) {
				return;
			}

			setDelayUpdates( normalizeDays( detail.delay_updates ) );
		};

		window.addEventListener( DELAY_SAVED_EVENT, onDelaySaved );
		return () => {
			window.removeEventListener( DELAY_SAVED_EVENT, onDelaySaved );
		};
	}, [] );

	/**
	 * Ignore dismiss attempts while a request is still running.
	 */
	const ignoreDismiss = useCallback( () => {}, [] );

	const finishAction = useCallback(
		( message: string, type: NoticeState[ 'type' ] ) => {
			isRunning.current = false;
			setProgressLabel( null );
			showNotice( message, type );
		},
		[ showNotice ]
	);

	const runAction = useCallback(
		( paletteAction: PaletteAction ) => {
			paletteAction.close?.();

			if ( isRunning.current ) {
				return;
			}

			isRunning.current = true;
			setProgressLabel( paletteAction.progressLabel );

			void sendCommand< MessagePayload >( paletteAction.action, {
				nonce: paletteAction.nonce,
				...paletteAction.data,
			} )
				.then( ( response ) => {
					finishAction(
						response.data.data?.message ||
							paletteAction.fallbackMessage,
						getForceUpdatesNoticeType( response.data.data?.status )
					);
				} )
				.catch( () => {
					finishAction( paletteAction.errorMessage, 'error' );
				} );
		},
		[ finishAction ]
	);

	useCommand( {
		name: 'updatebee/refresh-updates',
		label: __( 'Refresh updates', 'updatebee' ),
		searchLabel: __(
			'Refresh plugin, theme, and core updates',
			'updatebee'
		),
		icon: <UpdateIcon />,
		keywords: COMMAND_KEYWORDS,
		callback: ( { close } ) => {
			runAction( {
				action: 'updatebee_refresh_updates',
				nonce: updatebeeCommands.refreshUpdatesNonce,
				progressLabel: __( 'Refreshing updates…', 'updatebee' ),
				fallbackMessage: __(
					'Updates have been refreshed.',
					'updatebee'
				),
				errorMessage: __(
					'Updates could not be refreshed.',
					'updatebee'
				),
				close,
			} );
		},
	} );

	useCommand( {
		name: 'updatebee/force-updates',
		label: __( 'Force updates', 'updatebee' ),
		searchLabel: __( 'Force plugin, theme, and core updates', 'updatebee' ),
		icon: <UpdateIcon />,
		keywords: COMMAND_KEYWORDS,
		callback: ( { close } ) => {
			close();
			if ( isRunning.current ) {
				return;
			}

			setForceUpdatesOpen( true );
		},
	} );

	useCommand( {
		name: 'updatebee/change-update-delay',
		label: __( 'Change update delay', 'updatebee' ),
		searchLabel: __( 'Delay plugin and theme updates', 'updatebee' ),
		icon: <UpdateIcon />,
		keywords: [ ...COMMAND_KEYWORDS, 'delay' ],
		callback: ( { close } ) => {
			close();
			if ( isRunning.current || isSavingDelayRef.current ) {
				return;
			}

			setDelayError( '' );
			setDelayModalOpen( true );
		},
	} );

	/**
	 * Close the force-updates confirmation without starting a run.
	 */
	const handleCloseForceUpdates = useCallback( () => {
		setForceUpdatesOpen( false );
	}, [] );

	/**
	 * Start force updates after the user confirms.
	 *
	 * @param skipDelay                      Whether this run should ignore the update delay.
	 * @param ignoreAutomaticUpdaterDisabled Whether to ignore the updater constant for this run.
	 */
	const handleConfirmForceUpdates = (
		skipDelay: boolean,
		ignoreAutomaticUpdaterDisabled: boolean
	) => {
		setForceUpdatesOpen( false );
		runAction( {
			action: 'updatebee_force_updates',
			nonce: updatebeeCommands.forceUpdatesNonce,
			progressLabel: __( 'Forcing updates…', 'updatebee' ),
			fallbackMessage: __( 'Force updates completed.', 'updatebee' ),
			errorMessage: __(
				'Force updates could not be completed.',
				'updatebee'
			),
			data: {
				...( skipDelay ? { skip_delay: true } : {} ),
				...( ignoreAutomaticUpdaterDisabled
					? { ignore_automatic_updater_disabled: true }
					: {} ),
			},
		} );
	};

	/**
	 * Close the delay modal without saving.
	 */
	const handleCloseDelay = useCallback( () => {
		if ( isSavingDelayRef.current ) {
			return;
		}

		setDelayModalOpen( false );
		setDelayError( '' );
	}, [] );

	/**
	 * Save the site-wide delay and tell other screens the new value.
	 *
	 * @param days Whole days to wait. Zero clears the delay.
	 */
	const handleSaveDelay = useCallback(
		( days: number ) => {
			if ( isSavingDelayRef.current ) {
				return;
			}

			isSavingDelayRef.current = true;
			setIsSavingDelay( true );
			setDelayError( '' );

			void sendCommand< DelaySavedPayload >(
				'updatebee_save_upcoming_delay',
				{
					nonce: updatebeeCommands.saveDelayNonce,
					delay_updates: days,
				}
			)
				.then( ( response ) => {
					const payload = response.data.data;
					setDelayUpdates(
						normalizeDays( payload?.delay_updates ?? days )
					);
					setDelayModalOpen( false );
					showNotice(
						payload?.message ||
							__( 'Update delay has been saved.', 'updatebee' ),
						'success'
					);
					window.dispatchEvent(
						new CustomEvent( DELAY_SAVED_EVENT, {
							detail: payload,
						} )
					);
				} )
				.catch( ( error: Error ) => {
					setDelayError(
						error.message ||
							__(
								'Update delay could not be saved.',
								'updatebee'
							)
					);
				} )
				.finally( () => {
					isSavingDelayRef.current = false;
					setIsSavingDelay( false );
				} );
		},
		[ showNotice ]
	);

	return (
		<>
			{ progressLabel && (
				<Modal
					className="updatebee-command-progress-modal"
					overlayClassName="updatebee-command-progress-overlay"
					title={ progressLabel }
					size="small"
					isDismissible={ false }
					shouldCloseOnClickOutside={ false }
					shouldCloseOnEsc={ false }
					onRequestClose={ ignoreDismiss }
				>
					<div className="updatebee-command-progress">
						<ReactSpinner1
							size={ 36 }
							speedMultiplier={ 1.3 }
							color="currentColor"
							aria-hidden
						/>
					</div>
				</Modal>
			) }
			<ForceUpdatesModal
				isOpen={ forceUpdatesOpen }
				delayEnabled={ updatebeeCommands.delayEnabled }
				ignoreAutomaticUpdaterDisabled={
					updatebeeCommands.ignoreAutomaticUpdaterDisabled
				}
				onClose={ handleCloseForceUpdates }
				onConfirm={ handleConfirmForceUpdates }
			/>
			<DelayUpdatesModal
				isOpen={ delayModalOpen }
				delayDays={ delayUpdates }
				isSaving={ isSavingDelay }
				errorMessage={ delayError }
				onClose={ handleCloseDelay }
				onSave={ handleSaveDelay }
			/>
			<FloatingNotice
				key={ notice.id }
				id={ notice.id }
				isVisible={ notice.isVisible }
				message={ notice.message }
				type={ notice.type }
				onClose={ handleClose }
			/>
		</>
	);
};

/**
 * Mount the command registration once the admin document is available.
 */
const mountUpdateCommands = (): void => {
	if ( document.getElementById( 'updatebee-command-notices' ) ) {
		return;
	}

	const rootElement = document.createElement( 'div' );
	rootElement.id = 'updatebee-command-notices';
	document.body.appendChild( rootElement );

	createRoot( rootElement ).render(
		<StrictMode>
			<UpdateCommands />
		</StrictMode>
	);
};

if ( document.body ) {
	mountUpdateCommands();
} else {
	window.addEventListener( 'DOMContentLoaded', mountUpdateCommands );
}
