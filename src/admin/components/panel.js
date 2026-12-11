/**
 * The layout surfaces shared by every DeVorbaWP screen (see style.scss and _tokens.scss): the page
 * header and the white panel with its header, body and footer. Presentational only.
 */

/**
 * Class names joined, the empty ones left out.
 *
 * @param {...(string|false|null|undefined)} names Class names.
 * @return {string} The class attribute.
 */
export function classNames( ...names ) {
	return names.filter( Boolean ).join( ' ' );
}

/**
 * The header of a screen: its title (the page h1), a short subtitle and the actions on the right.
 *
 * @param {Object}  props
 * @param {string}  props.title    Title.
 * @param {string}  props.subtitle Short description of the screen.
 * @param {Element} props.actions  Actions on the right.
 */
export function PageHeader( { title, subtitle, actions } ) {
	return (
		<div className="devorba-page-header">
			<div className="devorba-page-header__text">
				<h1 className="devorba-admin__title">{ title }</h1>
				{ subtitle && (
					<p className="devorba-page-header__subtitle">
						{ subtitle }
					</p>
				) }
			</div>
			{ actions && (
				<div className="devorba-page-header__actions">{ actions }</div>
			) }
		</div>
	);
}

/**
 * A white panel: a header (title, description, actions), the body and an optional footer. Given a
 * titleId, the panel is a region named by its title.
 *
 * @param {Object}  props
 * @param {string}  props.as          Element of the panel (default: section).
 * @param {string}  props.className   Extra classes.
 * @param {string}  props.title       Title (an h2).
 * @param {string}  props.titleId     Id of the title, which then names the panel.
 * @param {string}  props.description Muted sentence under the title.
 * @param {Element} props.actions     Actions on the right of the header.
 * @param {Element} props.footer      Footer content (buttons on the right).
 * @param {boolean} props.compact     Smaller padding.
 * @param {Element} props.children    Body.
 */
export default function Panel( {
	as: Tag = 'section',
	className,
	title,
	titleId,
	description,
	actions,
	footer,
	compact = false,
	children,
} ) {
	return (
		<Tag
			className={ classNames(
				'devorba-panel',
				compact && 'devorba-panel--compact',
				className
			) }
			aria-labelledby={ title && titleId ? titleId : undefined }
		>
			{ title && (
				<div className="devorba-panel__header">
					<div className="devorba-panel__heading">
						<h2 id={ titleId } className="devorba-panel__title">
							{ title }
						</h2>
						{ description && (
							<p className="devorba-panel__description">
								{ description }
							</p>
						) }
					</div>
					{ actions && (
						<div className="devorba-panel__actions">
							{ actions }
						</div>
					) }
				</div>
			) }
			<div className="devorba-panel__body">{ children }</div>
			{ footer && (
				<div className="devorba-panel__footer">{ footer }</div>
			) }
		</Tag>
	);
}
