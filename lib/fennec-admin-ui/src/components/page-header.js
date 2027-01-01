/**
 * Page header: Fennec mark, eyebrow, serif title, description, actions.
 */
import FennecMark from './fennec-mark';
import { cx } from './basics';

export default function PageHeader( {
	title,
	eyebrow,
	description,
	actions,
	children,
	mark = true,
	className,
	level = 1,
} ) {
	const Heading = `h${ level }`;
	const brand = window.fennecBrand;
	return (
		<header className={ cx( 'fui-page-header', className ) }>
			<div className="fui-page-header__main">
				{ mark &&
					( brand?.logo ? (
						<img src={ brand.logo } alt="" width="34" height="34" />
					) : (
						! brand?.custom && (
							<FennecMark
								size={ 34 }
								className="fui-page-header__mark"
							/>
						)
					) ) }
				<div className="fui-page-header__text">
					{ eyebrow && (
						<p className="fui-eyebrow">
							{ brand?.custom ? brand.name : eyebrow }
						</p>
					) }
					<Heading className="fui-page-header__title">
						{ title }
					</Heading>
					{ description && (
						<p className="fui-page-header__description">
							{ description }
						</p>
					) }
				</div>
			</div>
			{ actions && (
				<div className="fui-page-header__actions">{ actions }</div>
			) }
			{ children }
		</header>
	);
}
