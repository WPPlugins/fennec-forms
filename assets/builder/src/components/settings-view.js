/**
 * Settings view: general, confirmation, notifications, webhooks, plus tabs from
 * add-ons (`fennecForms.builder.settingsTabs`) and classic add-on sections.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, SelectControl, TextControl } from '@wordpress/components';
import { applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import {
	closeSmall,
	envelope,
	plus,
	settings as settingsIcon,
	shield,
	check,
	plugins as pluginsIcon,
	Icon,
	cog,
} from '@wordpress/icons';
import {
	Card,
	FieldRow,
	Notice,
	SegmentedControl,
	Tabs,
	TabPanel,
	ToggleRow,
	useToasts,
} from '@fennec/admin-ui';

import { useBuilder } from '../store';
import MergeTagInput from './merge-tag-input';
import { useCandidates } from './inspector';

const webhookIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		aria-hidden="true"
	>
		<path d="M10.6 4.2a4 4 0 0 1 3.4 6.1l2.3 3.9a4 4 0 1 1-1.3.8L12.7 11l-.7-1.2.7-1.1a2.5 2.5 0 1 0-4.4.3l-1.3.8a4 4 0 0 1 3.6-5.6ZM6.3 11.9l.8 1.3a2.5 2.5 0 1 0 3.8 2.2V14.6h5.7v1.5h-4.3a4 4 0 1 1-6-4.2Zm11.3 3.1a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5Z" />
	</svg>
);

function GeneralTab( { settings, set } ) {
	const { data, state, actions } = useBuilder();
	return (
		<>
			<Card title={ __( 'Basics', 'fennec-forms' ) }>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Form name', 'fennec-forms' ) }
					help={ __( 'Only you see this.', 'fennec-forms' ) }
					value={ state.doc.title }
					onChange={ actions.setTitle }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Submit button text', 'fennec-forms' ) }
					value={ settings.submit_label }
					onChange={ ( submit_label ) =>
						set( { submit_label }, 'submit_label' )
					}
				/>
				<SegmentedControl
					label={ __( 'Status', 'fennec-forms' ) }
					value={ state.doc.status }
					options={ [
						{
							value: 'draft',
							label: __(
								'Draft (only admins see it)',
								'fennec-forms'
							),
						},
						{
							value: 'publish',
							label: __( 'Published', 'fennec-forms' ),
						},
					] }
					onChange={ actions.setStatus }
				/>
			</Card>
			<Card
				title={ __( 'Spam protection', 'fennec-forms' ) }
				description={ __(
					'Every form has a honeypot, a minimum fill time, and a per-visitor rate limit. No setup needed.',
					'fennec-forms'
				) }
			>
				{ data.captcha ? (
					<ToggleRow
						label={ sprintf(
							/* translators: %s: CAPTCHA provider */ __(
								'Protect this form with %s',
								'fennec-forms'
							),
							data.captcha
						) }
						help={ __(
							'Turn off for forms behind a login, or where the extra check gets in the way.',
							'fennec-forms'
						) }
						checked={ settings.captcha !== false }
						onChange={ ( captcha ) => set( { captcha } ) }
					/>
				) : (
					<p className="fb-help">
						{ __(
							'For high-traffic or targeted forms, add Cloudflare Turnstile, hCaptcha, or reCAPTCHA once for the whole site.',
							'fennec-forms'
						) }{ ' ' }
						<a href={ data.urls.settings }>
							{ __( 'Spam settings', 'fennec-forms' ) }
						</a>
					</p>
				) }
			</Card>
		</>
	);
}

function ConfirmationTab( { settings, set } ) {
	return (
		<Card
			title={ __( 'After someone submits', 'fennec-forms' ) }
			description={ __(
				'Thank them on the page, or send them somewhere next.',
				'fennec-forms'
			) }
		>
			<SegmentedControl
				label={ __( 'Confirmation', 'fennec-forms' ) }
				value={
					settings.confirmation === 'redirect'
						? 'redirect'
						: 'message'
				}
				options={ [
					{
						value: 'message',
						label: __( 'Show a message', 'fennec-forms' ),
					},
					{
						value: 'redirect',
						label: __( 'Redirect to a page', 'fennec-forms' ),
					},
				] }
				onChange={ ( confirmation ) => set( { confirmation } ) }
			/>
			{ settings.confirmation === 'redirect' ? (
				<MergeTagInput
					label={ __( 'Redirect URL', 'fennec-forms' ) }
					value={ settings.redirect_url }
					onChange={ ( redirect_url ) =>
						set( { redirect_url }, 'redirect_url' )
					}
					placeholder="https://example.com/thank-you?plan={field:plan}"
					help={ __(
						'A full URL or a path on this site (/thank-you). Merge tags are URL-encoded, which is handy for conversion tracking. Without a URL, the message is shown.',
						'fennec-forms'
					) }
					fieldsOnly
					code
				/>
			) : (
				<MergeTagInput
					label={ __( 'Success message', 'fennec-forms' ) }
					value={ settings.success_message }
					onChange={ ( success_message ) =>
						set( { success_message }, 'success_message' )
					}
					multiline
					rows={ 4 }
					help={ __(
						'Merge tags work here, e.g. "Thanks, {field:name}!"',
						'fennec-forms'
					) }
				/>
			) }
		</Card>
	);
}

function NotificationsTab( { settings, set } ) {
	const { data, state, keys } = useBuilder();
	const emailFields = state.doc.fields.filter(
		( field ) => field.type === 'email' && keys[ field.uid ]
	);
	return (
		<>
			<Card
				title={ __( 'Email to you', 'fennec-forms' ) }
				description={ __(
					'Replies go straight to the person who submitted (Reply-To is set for you).',
					'fennec-forms'
				) }
			>
				<ToggleRow
					label={ __(
						'Email me when someone submits this form',
						'fennec-forms'
					) }
					checked={ !! settings.notify_enabled }
					onChange={ ( notify_enabled ) => set( { notify_enabled } ) }
				>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Send to', 'fennec-forms' ) }
						placeholder={ data.adminEmail }
						help={ sprintf(
							/* translators: %s: admin email */ __(
								'Comma-separated. Leave empty to use %s.',
								'fennec-forms'
							),
							data.adminEmail
						) }
						value={ settings.notify_to }
						onChange={ ( notify_to ) =>
							set( { notify_to }, 'notify_to' )
						}
					/>
					<MergeTagInput
						label={ __( 'Subject', 'fennec-forms' ) }
						value={ settings.notify_subject }
						onChange={ ( notify_subject ) =>
							set( { notify_subject }, 'notify_subject' )
						}
					/>
					<MergeTagInput
						label={ __( 'Message', 'fennec-forms' ) }
						value={ settings.notify_message }
						onChange={ ( notify_message ) =>
							set( { notify_message }, 'notify_message' )
						}
						multiline
						rows={ 6 }
						code
					/>
				</ToggleRow>
			</Card>
			<Card
				title={ __(
					'Confirmation to the person who submitted',
					'fennec-forms'
				) }
				description={ __(
					'A receipt they can keep. Sent to the email field you choose.',
					'fennec-forms'
				) }
			>
				<ToggleRow
					label={ __( 'Send a confirmation email', 'fennec-forms' ) }
					checked={ !! settings.confirm_enabled }
					onChange={ ( confirm_enabled ) =>
						set( { confirm_enabled } )
					}
				>
					{ emailFields.length ? (
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __(
								'Send to the address in',
								'fennec-forms'
							) }
							value={ settings.confirm_field }
							options={ [
								{
									value: '',
									label: __(
										'— Email field —',
										'fennec-forms'
									),
								},
								...emailFields.map( ( field ) => ( {
									value: keys[ field.uid ],
									label: field.label,
								} ) ),
							] }
							onChange={ ( confirm_field ) =>
								set( { confirm_field } )
							}
						/>
					) : (
						<Notice tone="warning">
							<p>
								{ __(
									'Add an Email field to the form first.',
									'fennec-forms'
								) }
							</p>
						</Notice>
					) }
					<MergeTagInput
						label={ __( 'Subject', 'fennec-forms' ) }
						value={ settings.confirm_subject }
						onChange={ ( confirm_subject ) =>
							set( { confirm_subject }, 'confirm_subject' )
						}
					/>
					<MergeTagInput
						label={ __( 'Message', 'fennec-forms' ) }
						value={ settings.confirm_message }
						onChange={ ( confirm_message ) =>
							set( { confirm_message }, 'confirm_message' )
						}
						multiline
						rows={ 6 }
					/>
				</ToggleRow>
			</Card>
		</>
	);
}

function WebhooksTab( { settings, set } ) {
	const { data } = useBuilder();
	const { show } = useToasts();
	const urls = Array.isArray( settings.webhook_urls )
		? settings.webhook_urls
		: String( settings.webhook_urls || '' )
				.split( /\r?\n/ )
				.filter( Boolean );
	const setUrls = ( next, coalesce ) =>
		set( { webhook_urls: next }, coalesce );
	const invalid = ( url ) =>
		url.trim() && ! /^https?:\/\/[^\s/]+\.[^\s]+/i.test( url.trim() );

	return (
		<>
			<Card
				title={ __( 'Send submissions to other apps', 'fennec-forms' ) }
				description={ __(
					'Each submission is POSTed as signed JSON in the background: Zapier, Make, n8n, your CRM, or your own app. Private and local network addresses are refused.',
					'fennec-forms'
				) }
			>
				<div className="fb-urls">
					{ urls.map( ( url, index ) => (
						<div className="fb-url" key={ index }>
							<input
								type="url"
								className="fb-input fb-input--code"
								value={ url }
								placeholder="https://hooks.example.com/…"
								aria-label={ sprintf(
									/* translators: %d: webhook number */ __(
										'Webhook URL %d',
										'fennec-forms'
									),
									index + 1
								) }
								aria-invalid={ invalid( url ) || undefined }
								onChange={ ( event ) =>
									setUrls(
										urls.map( ( item, i ) =>
											i === index
												? event.target.value
												: item
										),
										`webhook:${ index }`
									)
								}
							/>
							<Button
								icon={ closeSmall }
								size="small"
								label={ __( 'Remove URL', 'fennec-forms' ) }
								onClick={ () =>
									setUrls(
										urls.filter( ( _, i ) => i !== index )
									)
								}
							/>
							{ invalid( url ) && (
								<p className="fb-url__error">
									{ __(
										'Use a full http(s) address. Invalid URLs are dropped when you save.',
										'fennec-forms'
									) }
								</p>
							) }
						</div>
					) ) }
					{ ! urls.length && (
						<p className="fb-help">
							{ __( 'No webhooks yet.', 'fennec-forms' ) }
						</p>
					) }
				</div>
				<div>
					<Button
						variant="secondary"
						size="compact"
						icon={ plus }
						onClick={ () => setUrls( [ ...urls, '' ] ) }
					>
						{ __( 'Add webhook URL', 'fennec-forms' ) }
					</Button>
				</div>
				{ ! data.proActive && (
					<Notice tone="pro" icon={ null }>
						<p>
							{ __(
								'Deliveries are tried once. Fennec Forms Pro retries failures with backoff and keeps a delivery log on each entry.',
								'fennec-forms'
							) }{ ' ' }
							<a
								href={ data.proUrl }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ __( 'See Pro', 'fennec-forms' ) }
							</a>
						</p>
					</Notice>
				) }
			</Card>
			{ settings.webhook_secret && (
				<Card
					title={ __( 'Signing secret', 'fennec-forms' ) }
					description={ __(
						'Requests carry X-Fennec-Signature: t=<time>,v1=<HMAC-SHA256 of "<time>.<body>">, so the receiver can check they came from this site.',
						'fennec-forms'
					) }
				>
					<div className="fb-copy-row">
						<code className="fennec-secret">
							{ settings.webhook_secret }
						</code>
						<Button
							size="small"
							variant="tertiary"
							onClick={ () => {
								window.navigator.clipboard?.writeText(
									settings.webhook_secret
								);
								show(
									__(
										'Signing secret copied',
										'fennec-forms'
									)
								);
							} }
						>
							{ __( 'Copy', 'fennec-forms' ) }
						</Button>
					</div>
					<ToggleRow
						label={ __(
							'Generate a new secret when I save',
							'fennec-forms'
						) }
						help={ __(
							'Receivers using the old secret will reject requests until you update them.',
							'fennec-forms'
						) }
						checked={ !! settings.webhook_regenerate }
						onChange={ ( webhook_regenerate ) =>
							set( { webhook_regenerate } )
						}
					/>
				</Card>
			) }
		</>
	);
}

/**
 * Hosts the classic `fennec_forms_builder_settings` output (server-rendered by
 * add-ons without builder UI). Its inputs are saved with the form.
 */
function LegacyHost() {
	const ref = useRef();
	useEffect( () => {
		const form = document.getElementById( 'fennec-builder-legacy' );
		if ( ! form || ! ref.current ) {
			return undefined;
		}
		const home = form.parentNode;
		const next = form.nextSibling;
		ref.current.appendChild( form );
		form.hidden = false;
		return () => {
			form.hidden = true;
			home.insertBefore( form, next );
		};
	}, [] );
	return (
		<Card
			title={ __( 'Add-on settings', 'fennec-forms' ) }
			description={ __(
				'Settings from other plugins that extend this form.',
				'fennec-forms'
			) }
		>
			<div ref={ ref } className="fb-legacy" />
		</Card>
	);
}

export default function SettingsView() {
	const { state, data, actions, keys } = useBuilder();
	const settings = state.doc.settings;
	const set = ( patch, coalesce ) =>
		actions.updateSettings( patch, coalesce );
	const [ tab, setTab ] = useState( 'general' );
	const candidates = useCandidates( null );

	const context = {
		settings,
		updateSettings: set,
		fields: state.doc.fields,
		keys,
		candidates,
		data,
	};
	const extensionTabs = (
		applyFilters( 'fennecForms.builder.settingsTabs', [], context ) || []
	).filter( ( item ) => item?.name && item.render );

	const tabs = [
		{ name: 'general', title: __( 'General', 'fennec-forms' ), icon: cog },
		{
			name: 'confirmation',
			title: __( 'Confirmation', 'fennec-forms' ),
			icon: check,
		},
		{
			name: 'notifications',
			title: __( 'Notifications', 'fennec-forms' ),
			icon: envelope,
		},
		{
			name: 'webhooks',
			title: __( 'Webhooks', 'fennec-forms' ),
			icon: webhookIcon,
		},
		...extensionTabs.map( ( item ) => ( {
			name: item.name,
			title: item.title,
			icon: item.icon || shield,
			badge: item.badge,
		} ) ),
		...( data.hasLegacy
			? [
					{
						name: 'legacy',
						title: __( 'Add-ons', 'fennec-forms' ),
						icon: pluginsIcon,
					},
				]
			: [] ),
	];
	const current = tabs.some( ( item ) => item.name === tab )
		? tab
		: 'general';

	return (
		<div className="fb-settings">
			<nav
				className="fb-settings__nav"
				aria-label={ __( 'Form settings', 'fennec-forms' ) }
			>
				<p className="fui-eyebrow">
					{ __( 'Form settings', 'fennec-forms' ) }
				</p>
				<Tabs
					id="fb-settings"
					label={ __( 'Form settings', 'fennec-forms' ) }
					orientation="vertical"
					variant="nav"
					tabs={ tabs }
					selected={ current }
					onSelect={ setTab }
				/>
			</nav>
			<div className="fb-settings__content">
				<TabPanel
					id="fb-settings"
					name="general"
					selected={ current }
					className="fb-settings__panel"
				>
					<GeneralTab settings={ settings } set={ set } />
				</TabPanel>
				<TabPanel
					id="fb-settings"
					name="confirmation"
					selected={ current }
					className="fb-settings__panel"
				>
					<ConfirmationTab settings={ settings } set={ set } />
				</TabPanel>
				<TabPanel
					id="fb-settings"
					name="notifications"
					selected={ current }
					className="fb-settings__panel"
				>
					<NotificationsTab settings={ settings } set={ set } />
				</TabPanel>
				<TabPanel
					id="fb-settings"
					name="webhooks"
					selected={ current }
					className="fb-settings__panel"
				>
					<WebhooksTab settings={ settings } set={ set } />
				</TabPanel>
				{ extensionTabs.map( ( item ) => (
					<TabPanel
						key={ item.name }
						id="fb-settings"
						name={ item.name }
						selected={ current }
						className="fb-settings__panel"
					>
						{ item.render( context ) }
					</TabPanel>
				) ) }
				{ data.hasLegacy && (
					<TabPanel
						id="fb-settings"
						name="legacy"
						selected={ current }
						className="fb-settings__panel"
					>
						<LegacyHost />
					</TabPanel>
				) }
				<FieldRow className="fb-settings__foot">
					<p className="fb-help">
						<Icon icon={ settingsIcon } size={ 16 } />{ ' ' }
						{ __(
							'Site-wide options (CAPTCHA keys) live under Fennec Forms → Settings.',
							'fennec-forms'
						) }
					</p>
				</FieldRow>
			</div>
		</div>
	);
}
