/**
 * Simple SEO in the block editor's sidebar and before publishing (Simple_SEO_Editor::enqueue_panel).
 *
 * The SEO block under the text stays where the fields are; this panel shows what matters at a
 * glance: the SEO and readability scores, a page hidden from search engines, and what to fix first,
 * with a button that opens the SEO block. Before publishing it lists all that is bad. It shows the
 * analysis of the SEO block, which assets/js/admin.js shares (window.simpleSeoAnalysis and the
 * event simple-seo-analysis), and sends no request of its own.
 */
( function ( wp, data ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.editor || ! wp.element || ! wp.components || ! data || ! wp.editor.PluginDocumentSettingPanel ) {
		return;
	}

	var el        = wp.element.createElement;
	var useState  = wp.element.useState;
	var useEffect = wp.element.useEffect;

	// The last analysis of the SEO block, redrawn when a new one comes.
	function useAnalysis() {
		var state = useState( window.simpleSeoAnalysis || null );
		var set   = state[ 1 ];

		useEffect( function () {
			function take( event ) {
				set( event.detail || null );
			}
			document.addEventListener( 'simple-seo-analysis', take );
			if ( window.simpleSeoAnalysis ) {
				set( window.simpleSeoAnalysis );
			}

			return function () {
				document.removeEventListener( 'simple-seo-analysis', take );
			};
		}, [] );

		return state[ 0 ];
	}

	/*
	 * Why the page is hidden from search engines, '' when it is not: the whole site closed, its own
	 * noindex, the noindex of its type of page. The server said it for the choice as saved (its
	 * filter included); a choice changed in the SEO block is weighed here.
	 */
	function hidden() {
		var index = data.index;
		var field = document.getElementById( 'simple-seo-field-index' );
		var own   = field ? field.value : index.own;

		if ( index.site ) {
			return 'site';
		}
		if ( own === index.own ) {
			if ( ! index.now ) {
				return '';
			}
			return 'noindex' === own ? 'own' : ( '' === own && index.type ? 'type' : 'other' );
		}
		if ( 'noindex' === own ) {
			return 'own';
		}

		return '' === own && index.type ? 'type' : '';
	}

	function useHidden() {
		var state = useState( hidden );
		var set   = state[ 1 ];

		useEffect( function () {
			function look( event ) {
				if ( event.target && 'simple-seo-field-index' === event.target.id ) {
					set( hidden() );
				}
			}
			document.addEventListener( 'change', look );

			return function () {
				document.removeEventListener( 'change', look );
			};
		}, [] );

		return state[ 0 ];
	}

	/*
	 * What to fix: the note of a missing keyphrase first (the SEO checks wait for it), in words of
	 * the panel, which has no checks under it; then the bad checks of SEO and of readability.
	 */
	function problems( result, notes ) {
		var list = [];
		if ( ! result ) {
			return list;
		}
		var seo     = Array.isArray( result.checks ) ? result.checks : [];
		var reading = result.readability && Array.isArray( result.readability.checks ) ? result.readability.checks : [];

		if ( notes ) {
			seo.forEach( function ( check ) {
				if ( 'info' === check.status ) {
					list.push( 'keyphrase' === check.id ? { id: check.id, status: check.status, text: data.keyphrase } : check );
				}
			} );
		}
		seo.concat( reading ).forEach( function ( check ) {
			if ( 'bad' === check.status ) {
				list.push( check );
			}
		} );

		return list;
	}

	// On a phone the sidebar and the checks before publishing cover the editor: they close first.
	function uncover() {
		var viewport = wp.data.select( 'core/viewport' );
		if ( ! viewport || ! viewport.isViewportMatch( '< medium' ) ) {
			return;
		}
		var area   = wp.data.dispatch( 'core/interface' );
		var editor = wp.data.dispatch( 'core/editor' );
		if ( area && 'function' === typeof area.disableComplementaryArea ) {
			area.disableComplementaryArea( 'core' );
		}
		if ( editor && 'function' === typeof editor.closePublishSidebar ) {
			editor.closePublishSidebar();
		}
	}

	// The SEO block, opened at the analysis: the pane of the boxes, the box, its section.
	function openBox() {
		var box    = document.getElementById( 'simple-seo' );
		var editor = wp.data && wp.data.select( 'core/editor' );
		if ( wp.data ) {
			uncover();
		}
		if ( editor && 'function' === typeof editor.isEditorPanelEnabled && ! editor.isEditorPanelEnabled( 'meta-box-simple-seo' ) ) {
			wp.data.dispatch( 'core/editor' ).toggleEditorPanelEnabled( 'meta-box-simple-seo' );
		}
		var pane = document.querySelector( '.edit-post-meta-boxes-main__presenter button[aria-expanded="false"]' );
		if ( pane ) {
			pane.click();
		}
		if ( ! box ) {
			return;
		}
		if ( box.classList.contains( 'closed' ) ) {
			var handle = box.querySelector( '.handlediv' );
			if ( handle ) {
				handle.click();
			}
		}
		var section = box.querySelector( '[data-simple-seo-section="analysis"]' );
		if ( section ) {
			section.open = true;
		}
		window.setTimeout( function () {
			var target = section || box;
			target.scrollIntoView( { block: 'start', behavior: 'smooth' } );
			var summary = section ? section.querySelector( 'summary' ) : null;
			if ( summary ) {
				summary.focus( { preventScroll: true } );
			}
		}, 100 );
	}

	function score( rating, text ) {
		return el( 'p', { className: 'simple-seo-analysis-score is-' + rating }, text );
	}

	// The title of a panel, with the SEO score, which a folded panel shows too.
	function title( result ) {
		return el( 'span', { className: 'simple-seo-glance-title' }, data.title, result ? el( 'span', { className: 'simple-seo-score is-' + result.rating, 'aria-label': data.score.replace( '%s', String( result.score ) ) }, String( result.score ) ) : null );
	}

	/*
	 * The panel's body. limit: how many problems at most (0 for all); notes: with the note of a
	 * missing keyphrase; calm: what it says when there is nothing to fix.
	 */
	function Summary( props ) {
		var result = props.result;
		var why    = props.hidden;
		var list   = problems( result, props.notes );
		var shown  = props.limit ? list.slice( 0, props.limit ) : list;
		var parts  = [];

		if ( result ) {
			parts.push( score( result.rating, data.score.replace( '%s', String( result.score ) ) ) );
			if ( result.readability ) {
				parts.push( 'none' === result.readability.rating ? score( 'none', data.unscored ) : score( result.readability.rating, data.readability.replace( '%s', String( result.readability.score ) ) ) );
			}
		}
		if ( why ) {
			parts.push( el( 'p', { className: 'simple-seo-glance-hidden' }, data.hidden[ why ] ) );
		}
		if ( result ) {
			if ( shown.length ) {
				if ( props.heading ) {
					parts.push( el( 'p', { className: 'simple-seo-glance-heading' }, props.heading ) );
				}
				parts.push( el( 'ul', { className: 'simple-seo-analysis-checks' }, shown.map( function ( check, index ) {
					return el( 'li', { key: check.id + '-' + index, className: 'is-' + check.status }, check.text );
				} ) ) );
			} else if ( ! why ) {
				parts.push( el( 'p', { className: 'description' }, props.calm ) );
			}
		}
		parts.push( el( wp.components.Button, { variant: 'secondary', className: 'simple-seo-glance-open', onClick: openBox }, data.open ) );

		return el.apply( null, [ 'div', { className: 'simple-seo-analysis simple-seo-glance' } ].concat( parts ) );
	}

	function Panels() {
		var result = useAnalysis();
		var why    = useHidden();
		var bad    = problems( result, false ).length > 0 || '' !== why;
		var items  = [
			el( wp.editor.PluginDocumentSettingPanel, { key: 'side', name: 'simple-seo', title: title( result ), className: 'simple-seo-side' },
				el( Summary, { result: result, hidden: why, limit: 3, notes: true, heading: data.first, calm: data.calm } )
			)
		];
		// No icon after the score: the panel would take the plugin's (icon ?? the plugin's).
		if ( wp.editor.PluginPrePublishPanel ) {
			items.push( el( wp.editor.PluginPrePublishPanel, { key: 'publish', title: title( result ), icon: false, initialOpen: bad, className: 'simple-seo-prepublish' },
				el( Summary, { result: result, hidden: why, limit: 0, notes: false, heading: '', calm: data.ready } )
			) );
		}

		return el.apply( null, [ wp.element.Fragment, null ].concat( items ) );
	}

	wp.plugins.registerPlugin( 'simple-seo', { render: Panels, icon: 'search' } );
}( window.wp, window.simpleSeoPanel ) );
