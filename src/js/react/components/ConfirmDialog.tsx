import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

type ConfirmDialogProps = {
	isOpen: boolean;
	title: string;
	message: string;
	confirmLabel: string;
	isDestructive?: boolean;
	onCancel: () => void;
	onConfirm: () => void;
};

const ConfirmDialog = ( props: ConfirmDialogProps ) => {
	const {
		isOpen,
		title,
		message,
		confirmLabel,
		isDestructive = false,
		onCancel,
		onConfirm,
	} = props;

	if ( ! isOpen ) {
		return null;
	}

	return (
		<Modal
			title={ title }
			onRequestClose={ onCancel }
			shouldCloseOnClickOutside={ false }
		>
			<p>{ message }</p>
			<div className="updatebee-confirm-dialog__actions">
				<Button variant="secondary" onClick={ onCancel }>
					{ __( 'Cancel', 'updatebee' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive={ isDestructive }
					onClick={ onConfirm }
				>
					{ confirmLabel }
				</Button>
			</div>
		</Modal>
	);
};

export default ConfirmDialog;
