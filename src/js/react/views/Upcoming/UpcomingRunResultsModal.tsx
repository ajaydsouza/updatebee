/**
 * Results from the latest logged update batch.
 */
import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { logsUrlForBatch } from '../../../utils/batch-param';

export type UpcomingRunResult =
	'success' | 'failure' | 'skipped' | 'delayed' | 'patches';

export type UpcomingRunResultItem = {
	name: string;
	from_version: string;
	to_version: string;
	update_type: string;
	result: UpcomingRunResult;
};

type UpcomingRunResultsModalProps = {
	isOpen: boolean;
	items: UpcomingRunResultItem[];
	logsUrl: string;
	batchId: string;
	onClose: () => void;
};

/**
 * Installed version and the version the run moved to.
 *
 * @param item One logged update.
 */
const versionLabel = ( item: UpcomingRunResultItem ): string => {
	if ( item.from_version && item.to_version ) {
		return `${ item.from_version } → ${ item.to_version }`;
	}

	return item.to_version || item.from_version;
};

/**
 * Result label for one row in the last run.
 *
 * @param result Stored result.
 */
const resultLabel = ( result: UpcomingRunResult ): string => {
	switch ( result ) {
		case 'success':
			return __( 'Successful', 'updatebee' );
		case 'failure':
			return __( 'Failed', 'updatebee' );
		case 'skipped':
			return __( 'Skipped', 'updatebee' );
		case 'delayed':
			return __( 'Skipped - Delayed', 'updatebee' );
		case 'patches':
			return __( 'Skipped - Patches Only', 'updatebee' );
		default:
			return '';
	}
};

/**
 * Color class for a last-run result.
 *
 * @param result Stored result.
 */
const resultClassName = ( result: UpcomingRunResult ): string => {
	if ( 'success' === result ) {
		return 'updatebee-upcoming-result-success';
	}

	if ( 'failure' === result ) {
		return 'updatebee-upcoming-result-failure';
	}

	return 'updatebee-upcoming-result-skipped';
};

/**
 * Short table of what the last batch updated.
 *
 * @param props Modal state and batch rows.
 */
const UpcomingRunResultsModal = ( props: UpcomingRunResultsModalProps ) => {
	const { isOpen, items, logsUrl, batchId, onClose } = props;

	if ( ! isOpen ) {
		return null;
	}

	const logsHref = logsUrlForBatch( logsUrl, batchId );

	return (
		<Modal
			className="updatebee-upcoming-results-modal"
			title={ __( 'Last update run', 'updatebee' ) }
			onRequestClose={ onClose }
		>
			<table className="updatebee-upcoming-results-table">
				<thead>
					<tr>
						<th scope="col">{ __( 'Update', 'updatebee' ) }</th>
						<th scope="col">{ __( 'Version', 'updatebee' ) }</th>
						<th scope="col">{ __( 'Result', 'updatebee' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( item, index ) => {
						return (
							<tr
								key={ `${ item.update_type }:${ item.name }:${ item.to_version }:${ index }` }
							>
								<td>{ item.name }</td>
								<td>{ versionLabel( item ) }</td>
								<td>
									<span
										className={ resultClassName(
											item.result
										) }
									>
										{ resultLabel( item.result ) }
									</span>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
			{ '' !== logsHref && (
				<div className="updatebee-upcoming-results-footer">
					<Button variant="secondary" href={ logsHref }>
						{ __( 'View logs', 'updatebee' ) }
					</Button>
				</div>
			) }
		</Modal>
	);
};

export default UpcomingRunResultsModal;
