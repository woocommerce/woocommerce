/**
 * External dependencies
 */
import { SelectControl as Select, Spinner } from '@wordpress/components';
import clsx from 'clsx';
import {
	createElement,
	Fragment,
	useEffect,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Search from '../search';
import SelectControl from '../select-control';
import {
	backwardsCompatibleCreateInterpolateElement as createInterpolateElement,
	textContent,
} from './utils';
import type {
	ActiveFilter,
	FilterComponentProps,
	FilterConfig,
	FilterRule,
} from './types';

export type AttributeFilterProps = FilterComponentProps;

type AttributeOption = {
	key: string;
	label: string;
};

type AttributeResponse = {
	id: number;
	name: string;
};

const getScreenReaderText = ( {
	attributeTerms,
	config,
	filter,
	selectedAttribute,
	selectedAttributeTerm,
}: {
	attributeTerms: AttributeOption[] | false;
	config: FilterConfig;
	filter: ActiveFilter;
	selectedAttribute: AttributeOption[];
	selectedAttributeTerm: string;
} ) => {
	if (
		! attributeTerms ||
		attributeTerms.length === 0 ||
		! selectedAttribute ||
		selectedAttribute.length === 0 ||
		selectedAttributeTerm === ''
	) {
		return '';
	}

	const rule: Partial< FilterRule > = Array.isArray( config.rules )
		? config.rules.find(
				( configRule ) => configRule.value === filter.rule
			) || {}
		: {};

	const attributeName = selectedAttribute[ 0 ].label;
	const termObject = attributeTerms.find(
		( { key } ) => key === selectedAttributeTerm
	);
	const attributeTerm = termObject && termObject.label;

	if ( ! attributeName || ! attributeTerm ) {
		return '';
	}

	const filterStr = createInterpolateElement(
		/* translators: Sentence fragment describing a product attribute match. Example: "Color Is Not Blue" - attribute = Color, equals = Is Not, value = Blue */
		__( '<attribute/> <equals/> <value/>', 'woocommerce' ),
		{
			attribute: <Fragment>{ attributeName }</Fragment>,
			equals: <Fragment>{ rule.label }</Fragment>,
			value: <Fragment>{ attributeTerm }</Fragment>,
		}
	);

	return textContent(
		createInterpolateElement( config.labels.title, {
			filter: <Fragment>{ filterStr }</Fragment>,
			rule: <Fragment />,
			title: <Fragment />,
		} )
	);
};

const AttributeFilter = ( props: AttributeFilterProps ) => {
	const { className, config, filter, isEnglish, onFilterChange } = props;
	const { rule, value } = filter;
	const { labels, rules } = config;

	const [ selectedAttribute, setSelectedAttribute ] = useState<
		AttributeOption[]
	>( [] );

	// Set selected attribute from filter value (in query string). Only an ID or custom attribute slug,
	// using the characters the attributes REST route accepts, may become part of the path.
	useEffect( () => {
		if (
			! selectedAttribute.length &&
			Array.isArray( value ) &&
			value[ 0 ] &&
			/^[A-Za-z0-9_-]+$/.test( String( value[ 0 ] ) )
		) {
			void apiFetch< AttributeResponse >( {
				path: `/wc-analytics/products/attributes/${ value[ 0 ] }`,
			} )
				.then( ( { id, name } ) => [
					{
						key: id.toString(),
						label: name,
					},
				] )
				.then( setSelectedAttribute );
		}
	}, [ value, selectedAttribute ] );

	const [ attributeTerms, setAttributeTerms ] = useState<
		AttributeOption[] | false
	>( [] );

	// Fetch all product attributes on mount.
	useEffect( () => {
		if ( ! selectedAttribute.length ) {
			return;
		}
		setAttributeTerms( false );
		void apiFetch< AttributeResponse[] >( {
			path: `/wc-analytics/products/attributes/${ selectedAttribute[ 0 ].key }/terms?per_page=100`,
		} )
			.then( ( terms ) =>
				terms.map( ( { id, name } ) => ( {
					key: id.toString(),
					label: name,
				} ) )
			)
			.then( setAttributeTerms );
	}, [ selectedAttribute ] );

	const [ selectedAttributeTerm, setSelectedAttributeTerm ] = useState(
		Array.isArray( value ) ? String( value[ 1 ] || '' ) : ''
	);

	const screenReaderText = getScreenReaderText( {
		attributeTerms,
		config,
		filter,
		selectedAttribute,
		selectedAttributeTerm,
	} );

	return (
		<fieldset
			className="woocommerce-filters-advanced__line-item"
			tabIndex={ 0 }
		>
			<legend className="screen-reader-text">{ labels.add || '' }</legend>
			<div
				className={ clsx( 'woocommerce-filters-advanced__fieldset', {
					'is-english': isEnglish,
				} ) }
			>
				{ createInterpolateElement( labels.title, {
					title: <span className={ className } />,
					rule: (
						<Select
							__next40pxDefaultSize
							className={ clsx(
								className,
								'woocommerce-filters-advanced__rule'
							) }
							options={ rules }
							value={ rule }
							onChange={ ( selectedValue ) =>
								onFilterChange( {
									property: 'rule',
									value: selectedValue,
								} )
							}
							aria-label={ labels.rule }
						/>
					),
					filter: (
						<div
							className={ clsx(
								className,
								'woocommerce-filters-advanced__attribute-fieldset'
							) }
						>
							{ ! Array.isArray( value ) ||
							! value.length ||
							selectedAttribute.length ? (
								<Search
									className="woocommerce-filters-advanced__input woocommerce-search"
									onChange={ ( [
										attr,
									]: AttributeOption[] ) => {
										setSelectedAttribute(
											attr ? [ attr ] : []
										);
										setSelectedAttributeTerm( '' );
										onFilterChange( {
											property: 'value',
											value: [ attr && attr.key ].filter(
												Boolean
											),
										} );
									} }
									type="attributes"
									placeholder={ __(
										'Attribute name',
										'woocommerce'
									) }
									multiple={ false }
									selected={ selectedAttribute }
									inlineTags
									aria-label={ __(
										'Attribute name',
										'woocommerce'
									) }
								/>
							) : (
								<Spinner />
							) }
							{ selectedAttribute.length > 0 &&
								( attributeTerms && attributeTerms.length ? (
									<Fragment>
										<span className="woocommerce-filters-advanced__attribute-field-separator">
											=
										</span>
										<SelectControl
											className="woocommerce-filters-advanced__input woocommerce-search"
											placeholder={ __(
												'Attribute value',
												'woocommerce'
											) }
											inlineTags
											isSearchable
											multiple={ false }
											showAllOnFocus
											options={ attributeTerms }
											selected={ selectedAttributeTerm }
											onChange={ ( term ) => {
												// Clearing the input using delete/backspace causes an empty array to be passed here.
												if (
													typeof term !== 'string'
												) {
													term = '';
												}
												setSelectedAttributeTerm(
													term
												);
												onFilterChange( {
													property: 'value',
													value: [
														selectedAttribute[ 0 ]
															.key,
														term,
													].filter( Boolean ),
												} );
											} }
										/>
									</Fragment>
								) : (
									<Spinner />
								) ) }
						</div>
					),
				} ) }
			</div>
			{ screenReaderText && (
				<span className="screen-reader-text">{ screenReaderText }</span>
			) }
		</fieldset>
	);
};

export default AttributeFilter;
