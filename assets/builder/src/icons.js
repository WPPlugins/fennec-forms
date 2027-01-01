/**
 * Icons for field types and templates (types from add-ons fall back to a
 * Dashicon named in their builder metadata, or a generic icon).
 */
import { Dashicon } from '@wordpress/components';
import {
	blockDefault,
	calendar,
	check,
	code,
	commentAuthorName,
	currencyDollar,
	envelope,
	file,
	formatListBullets,
	heading,
	link,
	mapMarker,
	math,
	megaphone,
	pageBreak,
	pages,
	paragraph,
	people,
	receipt,
	scheduled,
	shield,
	textHorizontal,
	unseen,
	payment,
	Icon,
} from '@wordpress/icons';

const radioIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M12 4.5a7.5 7.5 0 1 0 0 15 7.5 7.5 0 0 0 0-15ZM3 12a9 9 0 1 1 18 0 9 9 0 0 1-18 0Zm9-3.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7Z" />
	</svg>
);
const selectIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M4 6.5h16a1.5 1.5 0 0 1 1.5 1.5v8a1.5 1.5 0 0 1-1.5 1.5H4A1.5 1.5 0 0 1 2.5 16V8A1.5 1.5 0 0 1 4 6.5Zm0 1.5v8h16V8H4Zm11.5 2.5 2 2.5 2-2.5h-4Z" />
	</svg>
);
const checkboxIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M6 4.5h12A1.5 1.5 0 0 1 19.5 6v12a1.5 1.5 0 0 1-1.5 1.5H6A1.5 1.5 0 0 1 4.5 18V6A1.5 1.5 0 0 1 6 4.5ZM6 6v12h12V6H6Zm10.1 3.1-5.3 6.2-3.1-2.6.96-1.15 1.97 1.64 4.33-5.07 1.14.98Z" />
	</svg>
);
const numberIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M9.3 4.6 8.7 8H5v1.5h3.4l-.8 5H4v1.5h3.3l-.6 3.4 1.5.3.6-3.7h4.9l-.6 3.4 1.5.3.6-3.7H19v-1.5h-3.5l.8-5H20V8h-3.4l.6-3.4-1.5-.3-.6 3.7H10.2l.6-3.4-1.5-.3Zm.6 4.9h4.9l-.8 5H9.1l.8-5Z" />
	</svg>
);
const phoneIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M8 3.5h8A1.5 1.5 0 0 1 17.5 5v14a1.5 1.5 0 0 1-1.5 1.5H8A1.5 1.5 0 0 1 6.5 19V5A1.5 1.5 0 0 1 8 3.5ZM8 5v14h8V5H8Zm2.5 11.5h3V18h-3v-1.5Z" />
	</svg>
);
const consentIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M12 3 5 5.8V11c0 4.3 2.9 8.3 7 9.5 4.1-1.2 7-5.2 7-9.5V5.8L12 3Zm5.5 8c0 3.5-2.3 6.8-5.5 7.9-3.2-1.1-5.5-4.4-5.5-7.9V6.8L12 4.6l5.5 2.2V11Zm-7.7.6-1.1 1 2.6 2.8 5-5.3-1.1-1-3.9 4.1-1.5-1.6Z" />
	</svg>
);

export const TYPE_ICONS = {
	text: textHorizontal,
	textarea: paragraph,
	email: envelope,
	number: numberIcon,
	phone: phoneIcon,
	url: link,
	date: calendar,
	time: scheduled,
	name: commentAuthorName,
	address: mapMarker,
	select: selectIcon,
	radio: radioIcon,
	checkbox: checkboxIcon,
	file,
	consent: consentIcon,
	hidden: unseen,
	section: heading,
	html: code,
	page_break: pageBreak,
	calculation: math,
	payment,
	price: currencyDollar,
	product: receipt,
};

export const TEMPLATE_ICONS = {
	envelope,
	receipt,
	people,
	calendar,
	megaphone,
	pages,
	check,
	shield,
	list: formatListBullets,
	blank: blockDefault,
};

/**
 * @param {Object} props
 * @param {string} props.type   Type key.
 * @param {Object} [props.meta] Type metadata (may name a Dashicon).
 * @param {number} [props.size]
 */
export function TypeIcon( { type, meta, size = 20 } ) {
	if ( TYPE_ICONS[ type ] ) {
		return <Icon icon={ TYPE_ICONS[ type ] } size={ size } />;
	}
	if ( meta?.icon && /^dashicons-[a-z0-9-]+$/.test( meta.icon ) ) {
		return (
			<Dashicon
				icon={ meta.icon.replace( /^dashicons-/, '' ) }
				size={ size }
			/>
		);
	}
	return <Icon icon={ blockDefault } size={ size } />;
}
