/**
 * Results from the latest logged update batch.
 */
import { Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export type UpcomingRunResult = 'success' | 'failure';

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
 * Short table of what the last batch updated.
 *
 * @param props Modal state and batch rows.
 */
const UpcomingRunResultsModal = ( props: UpcomingRunResultsModalProps ) => {
	const { isOpen, items, onClose } = props;

	if ( ! isOpen ) {
		return null;
	}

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
						const succeeded = 'success' === item.result;

						return (
							<tr
								key={ `${ item.update_type }:${ item.name }:${ item.to_version }:${ index }` }
							>
								<td>{ item.name }</td>
								<td>{ versionLabel( item ) }</td>
								<td>
									<span
										className={
											succeeded
												? 'updatebee-upcoming-result-success'
												: 'updatebee-upcoming-result-failure'
										}
									>
										{ succeeded
											? __( 'Successful', 'updatebee' )
											: __( 'Failed', 'updatebee' ) }
									</span>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		</Modal>
	);
};

export default UpcomingRunResultsModal;
