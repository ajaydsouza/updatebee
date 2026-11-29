/**
 * Upcoming plugin and theme updates.
 */
import {
	Notice,
	Tooltip,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalTruncate as Truncate,
} from '@wordpress/components';
import {
	DataViews,
	filterSortAndPaginate,
	type Field,
	type View,
} from '@wordpress/dataviews';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { cancelCircleFilled, published, scheduled } from '@wordpress/icons';
import {
	Badge,
	Button,
	Stack,
	useEnableWpCompatOverlaySlot,
} from '@wordpress/ui';
import ChangelogModal from '../../components/ChangelogModal';
import DelayUpdatesModal from '../../components/DelayUpdatesModal';
import FloatingNotice from '../../components/FloatingNotice';
import sendCommand from '../../../utils/SendCommand';
import { DATAVIEWS_STORAGE_KEYS } from '../../../utils/dataviews-view-storage';
import { ErrorFallback } from '../../components/ErrorBoundary';
import Loader from '../../components/Loader';
import usePersistedDataView from '../../hooks/usePersistedDataView';
import UpcomingRunResultsModal, {
	type UpcomingRunResultItem,
} from './UpcomingRunResultsModal';
import { getUpcomingActions } from './upcoming-actions';

const DELAY_SAVED_EVENT = 'updatebee-delay-saved';

type Readiness =
	| 'blocked'
	| 'skipped'
	| 'version_controlled'
	| 'patch_held'
	| 'waiting'
	| 'unscheduled'
	| 'eligible';

type RunMoment = {
	date: string;
	time: string;
};

type ScheduleMoment = RunMoment & {
	timestamp: number;
};

export type UpcomingItem = {
	RowId: string;
	Id: string;
	Type: 'plugin' | 'theme';
	Name: string;
	TypeLabel: string;
	FromVersion: string;
	ToVersion: string;
	Schedule: string;
	Readiness: Readiness;
	AvailableAt: ScheduleMoment | null;
	InstallsAt: ScheduleMoment | null;
	Status: 'blocked' | 'skipped' | 'scheduled';
	HasPackage: boolean;
	FullyBlocked: boolean;
	Blocked: boolean;
	Skipped: boolean;
	CanUpdate: boolean;
	SkipNonce: string;
	BlockNonce: string;
	UpdateNonce: string;
	HasChangelog?: boolean;
	ChangelogNonce?: string;
};

type LastRun = RunMoment & {
	successful: number;
	failed: number;
	items: UpcomingRunResultItem[];
};

type UpcomingPayload = {
	items?: UpcomingItem[];
	next_run?: RunMoment | null;
	eligible?: number;
	waiting?: number;
	last_run?: LastRun | null;
	delay_updates?: number;
	message?: string;
};

type MessagePayload = {
	message?: string;
};

type NoticeIntent = 'success' | 'error';

type NoticeState = {
	message: string;
	intent: NoticeIntent;
};

const tableColumnStyles = {
	Name: {
		width: '240px',
		maxWidth: '320px',
	},
	Version: {
		width: '180px',
		maxWidth: '220px',
	},
	Schedule: {
		width: '280px',
		maxWidth: '360px',
	},
};

const defaultView: View = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 20,
	fields: [ 'Name', 'Version', 'Schedule' ],
	sort: {
		field: 'Name',
		direction: 'asc',
	},
	layout: {
		density: 'balanced',
		styles: tableColumnStyles,
	},
};

const fieldIds = defaultView.fields ?? [];

const UpcomingDataViews = ( props: { searchLabel: string } ) => {
	const { searchLabel } = props;

	return (
		<>
			<Stack
				direction="row"
				align="top"
				justify="space-between"
				className="dataviews__view-actions"
				gap="xs"
			>
				<Stack
					direction="row"
					justify="start"
					gap="sm"
					className="dataviews__search"
				>
					<DataViews.Search label={ searchLabel } />
					<DataViews.FiltersToggle />
				</Stack>
			</Stack>
			<DataViews.FiltersToggled className="dataviews-filters__container" />
			<DataViews.Layout />
		</>
	);
};

/**
 * Format the installed and offered versions.
 *
 * @param item Upcoming row.
 */
const versionLabel = ( item: UpcomingItem ): string =>
	`${ item.FromVersion } → ${ item.ToVersion }`;

/**
 * Status line for a readiness bucket.
 *
 * @param readiness Readiness bucket from the upcoming payload.
 */
const readinessLabel = ( readiness: string ): string => {
	switch ( readiness ) {
		case 'eligible':
			return __( 'Ready for next run', 'updatebee' );
		case 'waiting':
			return __( 'Waiting for delay', 'updatebee' );
		case 'blocked':
			return __( 'Blocked', 'updatebee' );
		case 'skipped':
			return __( 'Skipped', 'updatebee' );
		case 'patch_held':
			return __( 'Held - Patches Only', 'updatebee' );
		case 'version_controlled':
			return __( 'Version controlled', 'updatebee' );
		default:
			return __( 'Not scheduled', 'updatebee' );
	}
};

/**
 * Color tone for a readiness bucket.
 *
 * @param readiness Readiness bucket from the upcoming payload.
 */
const statusTone = ( readiness: string ): string => {
	if ( 'eligible' === readiness ) {
		return 'ready';
	}

	if ( 'waiting' === readiness ) {
		return 'delayed';
	}

	return 'neutral';
};

/**
 * Date and time joined for a schedule line.
 *
 * @param moment Schedule moment from the payload.
 */
const momentLabel = ( moment: ScheduleMoment | null | undefined ): string => {
	if ( ! moment || 'string' !== typeof moment.date || '' === moment.date ) {
		return '';
	}

	if ( 'string' !== typeof moment.time || '' === moment.time ) {
		return moment.date;
	}

	return sprintf(
		/* translators: 1: date, 2: time. */
		__( '%1$s at %2$s', 'updatebee' ),
		moment.date,
		moment.time
	);
};

/**
 * Schedule cell: status and its dates in one row.
 *
 * @param props      Component props.
 * @param props.item Upcoming row.
 */
const ScheduleCell = ( props: { item: UpcomingItem } ) => {
	const { item } = props;
	const readiness = item.Readiness;
	const tone = statusTone( readiness );
	const installs = momentLabel( item.InstallsAt );
	const available = momentLabel( item.AvailableAt );

	const label = readinessLabel( readiness );

	return (
		<div className="updatebee-upcoming-schedule">
			{ 'patch_held' === readiness ? (
				<Badge intent="medium">{ label }</Badge>
			) : (
				<span
					className={ `updatebee-upcoming-status updatebee-upcoming-status-${ tone }` }
				>
					{ 'eligible' === readiness && (
						<span aria-hidden="true">{ published }</span>
					) }
					{ 'waiting' === readiness && (
						<span aria-hidden="true">{ scheduled }</span>
					) }
					{ label }
				</span>
			) }
			{ 'eligible' === readiness && '' !== installs && (
				<span className="updatebee-upcoming-schedule-detail">
					{ installs }
				</span>
			) }
			{ 'waiting' === readiness && '' !== available && (
				<span className="updatebee-upcoming-schedule-detail">
					{ sprintf(
						/* translators: %s: date and time the delay expires. */
						__( 'Delay expires %s', 'updatebee' ),
						available
					) }
				</span>
			) }
			{ 'waiting' === readiness && '' !== installs && (
				<span className="updatebee-upcoming-schedule-detail">
					{ sprintf(
						/* translators: %s: date and time of the expected automatic install. */
						__( 'Expected run %s', 'updatebee' ),
						installs
					) }
				</span>
			) }
		</div>
	);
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

/**
 * Keep a date and time pair from the upcoming payload.
 *
 * @param value Incoming next-run value.
 */
const normalizeRunMoment = ( value: unknown ): RunMoment | null => {
	if ( ! value || 'object' !== typeof value ) {
		return null;
	}

	const moment = value as Partial< RunMoment >;
	if ( 'string' !== typeof moment.date || 'string' !== typeof moment.time ) {
		return null;
	}

	return {
		date: moment.date,
		time: moment.time,
	};
};

/**
 * Keep the last batch summary when it has rows to show.
 *
 * @param value Incoming last-run value.
 */
const normalizeLastRun = ( value: unknown ): LastRun | null => {
	const moment = normalizeRunMoment( value );
	if ( null === moment || ! value || 'object' !== typeof value ) {
		return null;
	}

	const candidate = value as Partial< LastRun >;
	const items = Array.isArray( candidate.items )
		? candidate.items.filter(
				( item ): item is UpcomingRunResultItem =>
					!! item &&
					'object' === typeof item &&
					'string' === typeof item.name &&
					( 'success' === item.result || 'failure' === item.result )
			)
		: [];

	if ( 0 === items.length ) {
		return null;
	}

	return {
		...moment,
		successful: normalizeDays( candidate.successful ),
		failed: normalizeDays( candidate.failed ),
		items,
	};
};

/**
 * Warning copy for an active site-wide delay.
 *
 * @param days Delay in whole days. Greater than zero.
 */
const delayNotice = ( days: number ): string => {
	const wait = sprintf(
		/* translators: %d: number of days updates wait before they can install. */
		_n(
			'Plugin and theme updates wait %d day before they can install automatically.',
			'Plugin and theme updates wait %d days before they can install automatically.',
			days,
			'updatebee'
		),
		days
	);

	return `${ wait } ${ __(
		'If an update is fixing a security issue, then your site will be unfixed for the time of the delay.',
		'updatebee'
	) }`;
};

/**
 * Upcoming updates table.
 */
const UpcomingUpdates = () => {
	useEnableWpCompatOverlaySlot();
	const [ items, setItems ] = useState< UpcomingItem[] >( [] );
	const [ nextRun, setNextRun ] = useState< RunMoment | null >( null );
	const [ eligibleCount, setEligibleCount ] = useState( 0 );
	const [ waitingCount, setWaitingCount ] = useState( 0 );
	const [ lastRun, setLastRun ] = useState< LastRun | null >( null );
	const [ isResultsOpen, setIsResultsOpen ] = useState( false );
	const [ delayUpdates, setDelayUpdates ] = useState( 0 );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ isError, setIsError ] = useState( false );
	const [ isBusy, setIsBusy ] = useState( false );
	const [ isChecking, setIsChecking ] = useState( false );
	const [ isSavingDelay, setIsSavingDelay ] = useState( false );
	const [ isDelayModalOpen, setIsDelayModalOpen ] = useState( false );
	const [ delayError, setDelayError ] = useState( '' );
	const [ loadAttempt, setLoadAttempt ] = useState( 0 );
	const [ notice, setNotice ] = useState< NoticeState | null >( null );
	const [ changelogItem, setChangelogItem ] = useState< UpcomingItem | null >(
		null
	);
	const { view, onChangeView, onReset } = usePersistedDataView(
		DATAVIEWS_STORAGE_KEYS.upcoming,
		defaultView,
		fieldIds
	);

	const showNotice = useCallback(
		( message: string, intent: NoticeIntent ) => {
			setNotice( { message, intent } );
		},
		[]
	);

	const applyPayload = useCallback(
		( payload: UpcomingPayload | undefined ) => {
			setItems( Array.isArray( payload?.items ) ? payload.items : [] );
			setNextRun( normalizeRunMoment( payload?.next_run ) );
			setEligibleCount( normalizeDays( payload?.eligible ) );
			setWaitingCount( normalizeDays( payload?.waiting ) );
			setLastRun( normalizeLastRun( payload?.last_run ) );
			setDelayUpdates( normalizeDays( payload?.delay_updates ) );
		},
		[]
	);

	const loadItems = useCallback( () => {
		setIsLoading( true );
		setIsError( false );

		return sendCommand< UpcomingPayload >(
			'updatebee_retrieve_upcoming_updates',
			{
				nonce: updatebeeUpcoming.retrieveUpcomingNonce,
			}
		)
			.then( ( response ) => {
				applyPayload( response.data.data );
			} )
			.catch( () => {
				setIsError( true );
			} )
			.finally( () => {
				setIsLoading( false );
			} );
	}, [ applyPayload ] );

	const openDelayModal = useCallback( () => {
		setDelayError( '' );
		setIsDelayModalOpen( true );
	}, [] );

	const closeDelayModal = useCallback( () => {
		if ( isSavingDelay ) {
			return;
		}

		setIsDelayModalOpen( false );
		setDelayError( '' );
	}, [ isSavingDelay ] );

	const onSaveDelay = useCallback(
		( days: number ) => {
			if ( isBusy || isSavingDelay ) {
				return;
			}

			setIsSavingDelay( true );
			setDelayError( '' );
			setNotice( null );

			sendCommand< UpcomingPayload >( 'updatebee_save_upcoming_delay', {
				nonce: updatebeeUpcoming.saveDelayNonce,
				delay_updates: days,
			} )
				.then( ( response ) => {
					const payload = response.data.data;
					applyPayload( payload );
					setIsDelayModalOpen( false );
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
					setIsSavingDelay( false );
				} );
		},
		[ applyPayload, isBusy, isSavingDelay, showNotice ]
	);

	useEffect( () => {
		void loadItems();
	}, [ loadAttempt, loadItems ] );

	useEffect( () => {
		const onDelaySaved = ( event: Event ) => {
			if ( ! ( event instanceof CustomEvent ) ) {
				return;
			}

			const detail = event.detail as UpcomingPayload | null;
			if ( ! detail || 'object' !== typeof detail ) {
				return;
			}

			applyPayload( detail );
		};

		window.addEventListener( DELAY_SAVED_EVENT, onDelaySaved );
		return () => {
			window.removeEventListener( DELAY_SAVED_EVENT, onDelaySaved );
		};
	}, [ applyPayload ] );

	const runAction = useCallback(
		(
			action: string,
			payload: Record< string, unknown >,
			fallback: string
		) => {
			if ( isBusy ) {
				return;
			}

			setIsBusy( true );
			setNotice( null );
			sendCommand< MessagePayload >( action, payload )
				.then( ( response ) => {
					showNotice(
						response.data.data?.message ||
							__( 'Action completed.', 'updatebee' ),
						'success'
					);
					return loadItems();
				} )
				.catch( ( error: Error ) => {
					showNotice( error.message || fallback, 'error' );
				} )
				.finally( () => {
					setIsBusy( false );
				} );
		},
		[ isBusy, loadItems, showNotice ]
	);

	const onSkip = useCallback(
		( item: UpcomingItem ) => {
			const action =
				'plugin' === item.Type
					? 'updatebee_skip_plugin_version'
					: 'updatebee_skip_theme_version';
			const assetKey = 'plugin' === item.Type ? 'file' : 'stylesheet';

			runAction(
				action,
				{
					nonce: item.SkipNonce,
					[ assetKey ]: item.Id,
					version: item.ToVersion,
					enabled: ! item.Skipped,
				},
				__( 'The version could not be skipped.', 'updatebee' )
			);
		},
		[ runAction ]
	);

	const onBlock = useCallback(
		( item: UpcomingItem ) => {
			const action =
				'plugin' === item.Type
					? 'updatebee_toggle_plugin_block_updates'
					: 'updatebee_toggle_theme_block_updates';
			const assetKey = 'plugin' === item.Type ? 'file' : 'stylesheet';

			runAction(
				action,
				{
					nonce: item.BlockNonce,
					[ assetKey ]: item.Id,
					enabled: ! item.Blocked,
				},
				__( 'Updates could not be blocked.', 'updatebee' )
			);
		},
		[ runAction ]
	);

	const onChangelog = useCallback( ( item: UpcomingItem ) => {
		setChangelogItem( item );
	}, [] );

	const onUpdate = useCallback(
		( item: UpcomingItem ) => {
			const action =
				'plugin' === item.Type
					? 'updatebee_update_plugin'
					: 'updatebee_update_theme';
			const assetKey = 'plugin' === item.Type ? 'file' : 'stylesheet';

			runAction(
				action,
				{
					nonce: item.UpdateNonce,
					[ assetKey ]: item.Id,
				},
				'plugin' === item.Type
					? __( 'Plugin could not be updated.', 'updatebee' )
					: __( 'Theme could not be updated.', 'updatebee' )
			);
		},
		[ runAction ]
	);

	const actions = useMemo(
		() =>
			getUpcomingActions( {
				onSkip,
				onBlock,
				onUpdate,
				onChangelog,
			} ),
		[ onBlock, onChangelog, onSkip, onUpdate ]
	);

	const fields = useMemo< Field< UpcomingItem >[] >(
		() => [
			{
				id: 'Name',
				type: 'text',
				label: __( 'Update offer', 'updatebee' ),
				enableGlobalSearch: true,
				enableHiding: false,
				enableSorting: true,
				getValue: ( { item } ) =>
					`${ item.Name } ${ item.TypeLabel }`.trim(),
				render: ( { item } ) => (
					<Tooltip text={ item.Name }>
						<Truncate ellipsizeMode="tail" limit={ 35 }>
							{ item.Name }
						</Truncate>
					</Tooltip>
				),
			},
			{
				id: 'Version',
				type: 'text',
				label: __( 'Version', 'updatebee' ),
				enableGlobalSearch: true,
				enableSorting: true,
				getValue: ( { item } ) => versionLabel( item ),
				render: ( { item } ) => versionLabel( item ),
			},
			{
				id: 'Schedule',
				type: 'text',
				label: __( 'Schedule', 'updatebee' ),
				enableGlobalSearch: false,
				enableSorting: true,
				filterBy: {
					operators: [ 'is' ],
					isPrimary: true,
				},
				elements: [
					{
						value: 'eligible',
						label: __( 'Ready for next run', 'updatebee' ),
					},
					{
						value: 'waiting',
						label: __( 'Waiting for delay', 'updatebee' ),
					},
					{
						value: 'blocked',
						label: __( 'Blocked', 'updatebee' ),
					},
					{
						value: 'skipped',
						label: __( 'Skipped', 'updatebee' ),
					},
					{
						value: 'patch_held',
						label: __( 'Held - Patches Only', 'updatebee' ),
					},
					{
						value: 'version_controlled',
						label: __( 'Version controlled', 'updatebee' ),
					},
					{
						value: 'unscheduled',
						label: __( 'Not scheduled', 'updatebee' ),
					},
				],
				getValue: ( { item } ) => item.Readiness,
				render: ( { item } ) => <ScheduleCell item={ item } />,
			},
		],
		[]
	);

	const { data: visibleItems, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items, view, fields ),
		[ fields, items, view ]
	);

	const onCheckNow = () => {
		if ( isBusy ) {
			return;
		}

		setIsBusy( true );
		setIsChecking( true );
		setNotice( null );
		sendCommand< MessagePayload >( 'updatebee_refresh_updates', {
			nonce: updatebeeUpcoming.refreshNonce,
		} )
			.then( ( response ) => {
				showNotice(
					response.data.data?.message ||
						__( 'Updates have been force refreshed.', 'updatebee' ),
					'success'
				);
				return loadItems();
			} )
			.catch( ( error: Error ) => {
				showNotice(
					error.message ||
						__( 'Updates could not be refreshed.', 'updatebee' ),
					'error'
				);
			} )
			.finally( () => {
				setIsBusy( false );
				setIsChecking( false );
			} );
	};

	if ( isLoading && ! isChecking && 0 === items.length && ! isError ) {
		return <Loader />;
	}

	if ( isError && 0 === items.length ) {
		return (
			<ErrorFallback
				heading={ __( 'Upcoming updates', 'updatebee' ) }
				message={ __(
					'Upcoming updates could not be loaded. Try again or reload the page.',
					'updatebee'
				) }
				onRetry={ () => {
					setLoadAttempt( ( attempt ) => attempt + 1 );
				} }
			/>
		);
	}

	return (
		<div className="updatebee-upcoming-tab">
			<div className="updatebee-upcoming-toolbar">
				<div>
					<h1>{ __( 'Upcoming updates', 'updatebee' ) }</h1>
					<p className="description">
						{ __(
							'Manage updates before they are installed automatically.',
							'updatebee'
						) }
					</p>
				</div>
				<div className="updatebee-upcoming-toolbar-actions">
					<Button
						variant="outline"
						disabled={ isBusy }
						loading={ isChecking }
						loadingAnnouncement={ __(
							'Checking for updates',
							'updatebee'
						) }
						onClick={ onCheckNow }
					>
						{ __( 'Check now', 'updatebee' ) }
					</Button>
				</div>
			</div>
			<div className="updatebee-upcoming-summary">
				<section className="updatebee-upcoming-summary-card">
					<p className="updatebee-upcoming-summary-label">
						{ __( 'Next scheduled run', 'updatebee' ) }
					</p>
					{ nextRun ? (
						<>
							<p className="updatebee-upcoming-summary-date">
								{ nextRun.date }
							</p>
							<p className="updatebee-upcoming-summary-time">
								{ nextRun.time }
							</p>
						</>
					) : (
						<p className="updatebee-upcoming-summary-date">
							{ __( 'Not scheduled', 'updatebee' ) }
						</p>
					) }
					<div className="updatebee-upcoming-summary-footer">
						<p className="updatebee-upcoming-summary-meta">
							{ sprintf(
								/* translators: 1: updates that will install on the next run. 2: updates still inside a delay. */
								__(
									'%1$d eligible · %2$d delayed',
									'updatebee'
								),
								eligibleCount,
								waitingCount
							) }
						</p>
						{ updatebeeUpcoming.showSchedules && (
							<a
								className="updatebee-upcoming-summary-action"
								href={ updatebeeUpcoming.schedulesUrl }
							>
								{ __( 'Change', 'updatebee' ) }
							</a>
						) }
					</div>
				</section>
				<section className="updatebee-upcoming-summary-card">
					<p className="updatebee-upcoming-summary-label">
						{ __( 'Last update run', 'updatebee' ) }
					</p>
					{ lastRun ? (
						<>
							<p className="updatebee-upcoming-summary-date">
								{ lastRun.date }
							</p>
							{ '' !== lastRun.time && (
								<p className="updatebee-upcoming-summary-time">
									{ lastRun.time }
								</p>
							) }
						</>
					) : (
						<p className="updatebee-upcoming-summary-date">
							{ __( 'No update runs yet', 'updatebee' ) }
						</p>
					) }
					{ lastRun && (
						<div className="updatebee-upcoming-summary-footer">
							<p className="updatebee-upcoming-summary-meta">
								{ 0 < lastRun.successful && (
									<span className="updatebee-upcoming-run-status updatebee-upcoming-run-status-success">
										<span aria-hidden="true">
											{ published }
										</span>
										{ sprintf(
											/* translators: %d: number of updates that installed. */
											_n(
												'%d successful',
												'%d successful',
												lastRun.successful,
												'updatebee'
											),
											lastRun.successful
										) }
									</span>
								) }
								{ 0 < lastRun.failed && (
									<span className="updatebee-upcoming-run-status updatebee-upcoming-run-status-failure">
										<span aria-hidden="true">
											{ cancelCircleFilled }
										</span>
										{ sprintf(
											/* translators: %d: number of updates that failed. */
											_n(
												'%d failed',
												'%d failed',
												lastRun.failed,
												'updatebee'
											),
											lastRun.failed
										) }
									</span>
								) }
							</p>
							<button
								type="button"
								className="updatebee-upcoming-summary-action"
								onClick={ () => {
									setIsResultsOpen( true );
								} }
							>
								{ __( 'View results', 'updatebee' ) }
							</button>
						</div>
					) }
				</section>
			</div>
			{ 0 < delayUpdates && (
				<div className="updatebee-upcoming-delay">
					<Notice status="warning" isDismissible={ false }>
						<span className="updatebee-upcoming-delay-copy">
							{ delayNotice( delayUpdates ) }
						</span>
						<Button
							variant="outline"
							disabled={ isBusy || isSavingDelay }
							onClick={ openDelayModal }
						>
							{ __( 'Change delay', 'updatebee' ) }
						</Button>
					</Notice>
				</div>
			) }
			<FloatingNotice
				isVisible={ null !== notice }
				message={ notice?.message ?? '' }
				type={ notice?.intent }
				onClose={ () => {
					setNotice( null );
				} }
			/>
			<DataViews
				data={ visibleItems }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				onReset={ onReset }
				actions={ actions }
				paginationInfo={ paginationInfo }
				isLoading={ ! isChecking && ( isBusy || isLoading ) }
				getItemId={ ( item ) => item.RowId }
				defaultLayouts={ {
					table: {
						layout: {
							density: 'balanced',
							styles: tableColumnStyles,
						},
					},
				} }
				empty={
					<p>
						{ 0 === items.length
							? __(
									'No plugin or theme updates are available.',
									'updatebee'
								)
							: __(
									'No updates match the current search.',
									'updatebee'
								) }
					</p>
				}
			>
				<UpcomingDataViews
					searchLabel={ __( 'Search updates', 'updatebee' ) }
				/>
			</DataViews>
			<UpcomingRunResultsModal
				isOpen={ isResultsOpen }
				items={ lastRun?.items ?? [] }
				onClose={ () => {
					setIsResultsOpen( false );
				} }
			/>
			<DelayUpdatesModal
				isOpen={ isDelayModalOpen }
				delayDays={ delayUpdates }
				isSaving={ isSavingDelay }
				errorMessage={ delayError }
				onClose={ closeDelayModal }
				onSave={ onSaveDelay }
			/>
			<ChangelogModal
				target={
					changelogItem && changelogItem.ChangelogNonce
						? {
								kind: changelogItem.Type,
								id: changelogItem.Id,
								name: changelogItem.Name,
								nonce: changelogItem.ChangelogNonce,
							}
						: null
				}
				onClose={ () => {
					setChangelogItem( null );
				} }
			/>
		</div>
	);
};

export default UpcomingUpdates;
