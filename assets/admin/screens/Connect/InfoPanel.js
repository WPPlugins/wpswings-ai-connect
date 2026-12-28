/**
 * "What an assistant can do" side panel.
 */
import { __ } from '@wordpress/i18n';

export default function InfoPanel() {
	return (
		<aside className="wps-ai-info" aria-labelledby="wps-ai-info-heading">
			<h2 id="wps-ai-info-heading" className="wps-ai-info__title">
				{ __( 'What an assistant can do', 'wpswings-ai-connect' ) }
			</h2>
			<div className="wps-ai-info__group">
				<h3 className="wps-ai-info__label">
					{ __( 'Read', 'wpswings-ai-connect' ) }
				</h3>
				<p className="wps-ai-info__text">
					{ __(
						'Posts, pages, media, comments, users, plugins and site settings.',
						'wpswings-ai-connect'
					) }
				</p>
			</div>
			<div className="wps-ai-info__group">
				<h3 className="wps-ai-info__label">
					{ __( 'Write', 'wpswings-ai-connect' ) }
				</h3>
				<p className="wps-ai-info__text">
					{ __(
						'Create, edit, schedule and trash posts and pages; upload media; manage categories, tags and menus. Every call is logged.',
						'wpswings-ai-connect'
					) }
				</p>
			</div>
			<p className="wps-ai-info__muted">
				{ __(
					'An assistant cannot manage plugins, themes, users or site settings. Connect only services you trust.',
					'wpswings-ai-connect'
				) }
			</p>
		</aside>
	);
}
