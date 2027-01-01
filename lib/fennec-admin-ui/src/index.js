/**
 * Fennec admin UI kit — the shared design system for Fennec plugin admin screens.
 *
 * Built on WordPress's own `@wordpress/element` (React) and `@wordpress/components`,
 * both loaded from core. Available to plugin scripts as the `fennec-admin-ui`
 * script dependency (global `window.fennec.adminUI`); in source, import from
 * '@fennec/admin-ui'. Wrap a screen in an element with class `fui` to get the
 * Fennec tokens (see index.scss).
 */
import './index.scss';

export { default as FennecMark } from './components/fennec-mark';
export { default as PageHeader } from './components/page-header';
export {
	Badge,
	Card,
	EmptyState,
	FieldRow,
	Kbd,
	Panel,
	Toolbar,
	ToolbarSeparator,
	cx,
} from './components/basics';
export { Tabs, TabPanel } from './components/tabs';
export { SegmentedControl, ToggleRow } from './components/controls';
export { Notice, ToastProvider, useToasts } from './components/notices';
export { SortableList, moveItem } from './components/reorderable-list';
export { Inspector, Modal } from './components/layout';
export {
	isApple,
	isTypingTarget,
	matchesShortcut,
	shortcutKeys,
} from './utils/shortcuts';
export { setStrings } from './utils/strings';

export const VERSION = '0.2.0';
