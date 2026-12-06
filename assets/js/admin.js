/**
 * Simple SEO admin: the "Insert structure" and AI buttons next to the SEO fields, the image pickers,
 * the search result preview, bulk editing (with alt texts of images filled from their names), the
 * rows of Local SEO for a local business, the sub-tabs and the menu of the settings on a phone, and
 * the import that goes on by itself.
 *
 * Empty field: the structure goes in as it is. Plain text without variables: the text takes the
 * place of {title} (or {excerpt}) in the structure, so the editor's words stay. A field that
 * already has variables: replaced by the structure.
 */
( function () {
	'use strict';

	var CONTENT_VARIABLES = [ '{title}', '{excerpt}' ];

	function fill( field, mask ) {
		var value = field.value.trim();

		if ( '' === value || -1 !== value.indexOf( '{' ) ) {
			return mask;
		}

		for ( var i = 0; i < CONTENT_VARIABLES.length; i++ ) {
			if ( -1 !== mask.indexOf( CONTENT_VARIABLES[ i ] ) ) {
				return mask.replace( CONTENT_VARIABLES[ i ], value );
			}
		}

		return mask;
	}

	/** Image fields: a media library frame for "Choose image", and "Remove image". */
	function imagePicker( event ) {
		var choose = event.target.closest( '.simple-seo-image-choose' );
		var remove = event.target.closest( '.simple-seo-image-remove' );
		var box    = ( choose || remove ) ? ( choose || remove ).closest( '.simple-seo-image' ) : null;
		if ( ! box ) {
			return false;
		}
		event.preventDefault();

		var input   = document.getElementById( box.getAttribute( 'data-target' ) );
		var preview = box.querySelector( '.simple-seo-image-preview' );
		var image   = preview ? preview.querySelector( 'img' ) : null;
		var unset   = box.querySelector( '.simple-seo-image-remove' );

		function show( url ) {
			if ( image ) {
				image.src = url;
			}
			[ preview, unset ].forEach( function ( element ) {
				if ( element ) {
					element.hidden = ! url;
				}
			} );
		}

		if ( remove ) {
			input.value = '';
			input.removeAttribute( 'data-simple-seo-image' );
			show( '' );
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			return true;
		}
		if ( ! window.wp || ! window.wp.media ) {
			return true;
		}

		// One media frame per picker, made on the first click: a new one every time would pile up in the page.
		if ( ! box.simpleSeoFrame ) {
			var frame = window.wp.media( {
				title: box.getAttribute( 'data-title' ),
				button: { text: box.getAttribute( 'data-button' ) },
				library: { type: 'image' },
				multiple: false
			} );
			frame.on( 'select', function () {
				var chosen = frame.state().get( 'selection' ).first().toJSON();
				var sizes  = chosen.sizes || {};
				input.value = chosen.id;
				// The card of a shared link (Simple_SEO_Share) shows it large, with its full size.
				input.setAttribute( 'data-simple-seo-image', JSON.stringify( { url: ( sizes.large || sizes.full || chosen ).url, width: chosen.width || 0, height: chosen.height || 0 } ) );
				show( sizes.thumbnail ? sizes.thumbnail.url : chosen.url );
				input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
			box.simpleSeoFrame = frame;
		}
		box.simpleSeoFrame.open();

		return true;
	}

	document.addEventListener( 'click', function ( event ) {
		if ( ! event.target.closest || imagePicker( event ) ) {
			return;
		}

		var button = event.target.closest( '.simple-seo-mask' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();

		var field = document.getElementById( button.getAttribute( 'data-target' ) );
		if ( ! field ) {
			return;
		}

		field.value = fill( field, button.getAttribute( 'data-mask' ) || '' );
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		field.focus();
	} );

	/*
	 * Fields with variables ({title}, {sep}…): the field keeps the template — what is saved, and what
	 * the other scripts read and write — and an editor in its place shows each variable as a chip with
	 * what it becomes on the page (data-simple-seo-vars), the variable and its meaning in the tip.
	 * An empty field shows its template the same way, faded.
	 */
	var VARIABLES = window.simpleSeoVariables || { labels: {}, names: {} };
	var VARIABLE  = /\{([a-z0-9_]+)\}/g;
	var SPACER    = String.fromCharCode( 0x200B );
	var SPACERS   = new RegExp( SPACER, 'g' );
	var chipped   = [];

	function isVariable( name ) {
		return Object.prototype.hasOwnProperty.call( VARIABLES.labels, name );
	}

	function variableChip( name, values ) {
		var value = Object.prototype.hasOwnProperty.call( values, name ) ? String( values[ name ] ) : '';
		var chip  = document.createElement( 'span' );
		chip.className = 'simple-seo-var' + ( '' === value ? ' is-empty' : '' );
		chip.contentEditable = 'false';
		chip.setAttribute( 'data-var', name );
		chip.textContent = '' !== value ? value : ( VARIABLES.names[ name ] || name );
		chip.title = '{' + name + '}' + ( VARIABLES.labels[ name ] ? ' · ' + VARIABLES.labels[ name ] : '' );

		return chip;
	}

	// A template as text and chips; a spacer after a chip with no text after it holds the caret there.
	function drawTemplate( target, template, values ) {
		target.textContent = '';
		var last = 0;
		template.replace( VARIABLE, function ( match, name, at ) {
			if ( ! isVariable( name ) ) {
				return match;
			}
			if ( at > last ) {
				target.appendChild( document.createTextNode( template.slice( last, at ) ) );
			}
			target.appendChild( variableChip( name, values ) );
			last = at + match.length;
			if ( last === template.length || '{' === template.charAt( last ) ) {
				target.appendChild( document.createTextNode( SPACER ) );
			}
			return match;
		} );
		if ( last < template.length ) {
			target.appendChild( document.createTextNode( template.slice( last ) ) );
		}
	}

	// The template an editor holds: its text, and each chip as its variable.
	function templateOf( node ) {
		var text = '';
		Array.prototype.forEach.call( node.childNodes, function ( child ) {
			if ( 3 === child.nodeType ) {
				text += child.nodeValue.replace( SPACERS, '' );
			} else if ( child.getAttribute && child.getAttribute( 'data-var' ) ) {
				text += '{' + child.getAttribute( 'data-var' ) + '}';
			} else if ( 'BR' === child.nodeName ) {
				text += '\n';
			} else {
				text += templateOf( child );
			}
		} );

		return text;
	}

	// Where the caret is, counted in the template.
	function caretOf( editor ) {
		var selection = window.getSelection();
		if ( ! selection || ! selection.rangeCount || ! editor.contains( selection.getRangeAt( 0 ).endContainer ) ) {
			return null;
		}
		var range = selection.getRangeAt( 0 );
		var probe = document.createRange();
		probe.selectNodeContents( editor );
		probe.setEnd( range.endContainer, range.endOffset );
		var holder = document.createElement( 'div' );
		holder.appendChild( probe.cloneContents() );

		return templateOf( holder ).length;
	}

	function placeCaret( editor, offset ) {
		var range = document.createRange();
		var count = 0;
		var placed = false;
		Array.prototype.some.call( editor.childNodes, function ( child ) {
			var isChip = !! ( child.getAttribute && child.getAttribute( 'data-var' ) );
			var length = 3 === child.nodeType ? child.nodeValue.replace( SPACERS, '' ).length : ( isChip ? child.getAttribute( 'data-var' ).length + 2 : templateOf( child ).length );
			if ( 3 === child.nodeType && offset <= count + length ) {
				var index = 0;
				var real = 0;
				while ( index < child.nodeValue.length && ( real < offset - count || SPACER === child.nodeValue.charAt( index ) ) ) {
					real += SPACER === child.nodeValue.charAt( index ) ? 0 : 1;
					index++;
				}
				range.setStart( child, index );
				placed = true;
			} else if ( offset <= count ) {
				range.setStartBefore( child );
				placed = true;
			} else if ( isChip && offset < count + length ) {
				range.setStartAfter( child );
				placed = true;
			}
			count += length;
			return placed;
		} );
		if ( ! placed ) {
			range.selectNodeContents( editor );
			range.collapse( false );
		}
		range.collapse( true );
		var selection = window.getSelection();
		selection.removeAllRanges();
		selection.addRange( range );
	}

	function initVariables( field ) {
		var values  = {};
		try {
			values = JSON.parse( field.getAttribute( 'data-simple-seo-vars' ) || '{}' ) || {};
		} catch ( error ) {
			values = {};
		}
		var multi   = 'TEXTAREA' === field.nodeName;
		var wrap    = document.createElement( 'div' );
		var editor  = document.createElement( 'div' );
		var shadow  = document.createElement( 'div' );
		var syncing = false;

		wrap.className   = 'simple-seo-vars-wrap';
		editor.className = 'simple-seo-vars' + ( multi ? ' is-multi' : '' );
		shadow.className = 'simple-seo-vars simple-seo-vars-placeholder' + ( multi ? ' is-multi' : '' );
		shadow.setAttribute( 'aria-hidden', 'true' );
		editor.setAttribute( 'role', 'textbox' );
		editor.setAttribute( 'aria-multiline', multi ? 'true' : 'false' );
		editor.setAttribute( 'spellcheck', 'true' );
		if ( field.getAttribute( 'aria-label' ) ) {
			editor.setAttribute( 'aria-label', field.getAttribute( 'aria-label' ) );
		}
		var label = field.id ? document.querySelector( 'label[for="' + field.id + '"]' ) : null;
		if ( label ) {
			label.id = label.id || field.id + '-label';
			editor.setAttribute( 'aria-labelledby', label.id );
			label.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				editor.focus();
			} );
		}
		if ( field.disabled ) {
			editor.classList.add( 'is-disabled' );
			editor.setAttribute( 'aria-disabled', 'true' );
		} else {
			editor.contentEditable = 'true';
		}

		field.parentNode.insertBefore( wrap, field );
		wrap.appendChild( shadow );
		wrap.appendChild( editor );
		wrap.appendChild( field );
		field.classList.add( 'simple-seo-vars-source' );
		field.setAttribute( 'tabindex', '-1' );
		field.setAttribute( 'aria-hidden', 'true' );

		function draw( keepCaret ) {
			var caret = keepCaret && document.activeElement === editor ? caretOf( editor ) : null;
			drawTemplate( editor, field.value, values );
			drawTemplate( shadow, field.value ? '' : field.getAttribute( 'placeholder' ) || '', values );
			shadow.hidden = '' !== field.value;
			if ( null !== caret ) {
				placeCaret( editor, caret );
			}
		}

		function send() {
			var template = templateOf( editor );
			template = multi ? template.replace( /\n$/, '' ) : template.replace( /\n/g, '' );
			if ( template !== field.value ) {
				syncing = true;
				field.value = template;
				field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				syncing = false;
			}
			shadow.hidden = '' !== field.value;
			// A variable typed in full becomes a chip; whatever else the browser put in goes back to text.
			var tidy = Array.prototype.every.call( editor.childNodes, function ( child ) {
				return 3 === child.nodeType ? ! /\{[a-z0-9_]+\}/.test( child.nodeValue ) || ! child.nodeValue.match( /\{([a-z0-9_]+)\}/g ).some( function ( one ) {
					return isVariable( one.slice( 1, -1 ) );
				} ) : !! ( child.getAttribute && child.getAttribute( 'data-var' ) );
			} );
			if ( ! tidy ) {
				draw( true );
			}
		}

		editor.addEventListener( 'input', send );
		editor.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				if ( multi ) {
					document.execCommand( 'insertText', false, '\n' );
				}
			}
		} );
		editor.addEventListener( 'paste', function ( event ) {
			event.preventDefault();
			var text = ( event.clipboardData || window.clipboardData ).getData( 'text' ) || '';
			document.execCommand( 'insertText', false, multi ? text : text.replace( /\s*[\r\n]+\s*/g, ' ' ) );
		} );
		editor.addEventListener( 'drop', function ( event ) {
			event.preventDefault();
		} );
		editor.addEventListener( 'blur', function () {
			draw( false );
		} );
		// What other scripts write into the field ("Insert structure", the AI, the keyword research).
		[ 'input', 'change' ].forEach( function ( type ) {
			field.addEventListener( type, function () {
				if ( ! syncing ) {
					draw( false );
					// "Insert structure" focuses the field after writing into it: the editor takes it.
					window.setTimeout( toEditor, 0 );
				}
			} );
		} );
		function toEditor() {
			if ( document.activeElement === field ) {
				editor.focus();
				placeCaret( editor, field.value.length );
			}
		}
		field.addEventListener( 'focus', toEditor );

		chipped.push( {
			update: function ( more ) {
				Object.keys( more ).forEach( function ( name ) {
					if ( undefined !== more[ name ] && null !== more[ name ] ) {
						values[ name ] = more[ name ];
					}
				} );
				draw( true );
			}
		} );
		draw( false );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-vars]' ), initVariables );

	// The values change with the page: the title and excerpt as they are typed (from the preview),
	// the separator as it is chosen on the Titles tab.
	document.addEventListener( 'simple-seo-values', function ( event ) {
		chipped.forEach( function ( one ) {
			one.update( event.detail || {} );
		} );
	} );
	document.addEventListener( 'change', function ( event ) {
		if ( event.target && 'radio' === event.target.type && /\[separator\]$/.test( event.target.name || '' ) ) {
			chipped.forEach( function ( one ) {
				one.update( { sep: event.target.value } );
			} );
		}
	} );

	/*
	 * The search result preview (Simple_SEO_Snippet): redone from the form while the SEO fields, the
	 * title, the excerpt and the address change. Until something changes it shows what PHP printed,
	 * with the filters of the theme, which the browser cannot run.
	 */
	var SEPARATOR_MARK = '\x1F';

	// The width search engines give a title and a description, and the font they measure it in.
	var LIMITS = {
		desktop: { title: [ 600, '20px Arial, sans-serif' ], description: [ 920, '14px Arial, sans-serif' ] },
		mobile: { title: [ 660, '18px Arial, sans-serif' ], description: [ 680, '14px Arial, sans-serif' ] }
	};

	// Fewer characters than this leave room for words that would help the page.
	var SHORT = { title: 30, description: 70 };

	// Smaller than this, the networks may show a shared image small (Simple_SEO_Share::SMALL).
	var SHARE_SMALL = [ 600, 315 ];

	var canvas = null;

	// What the search result preview shows now: the content analysis checks the same title and description.
	var lastSnippet = null;

	function textWidth( text, font ) {
		canvas = canvas || document.createElement( 'canvas' );
		var context = canvas.getContext( '2d' );
		context.font = font;
		// As Simple_SEO_Text_Width measures on the server: the widths of the letters, no kerning.
		context.fontKerning = 'none';

		return context.measureText( text ).width;
	}

	/** The longest start of the parts that fits with an ellipsis after it. */
	function fitting( parts, glue, width, font ) {
		var low  = 0;
		var high = parts.length;
		while ( low < high ) {
			var middle = Math.ceil( ( low + high ) / 2 );
			if ( textWidth( parts.slice( 0, middle ).join( glue ) + ' …', font ) <= width ) {
				low = middle;
			} else {
				high = middle - 1;
			}
		}

		return parts.slice( 0, low ).join( glue );
	}

	/** What a search engine shows of a text in the width it gives: cut at a word, with an ellipsis. */
	function fit( text, limit ) {
		if ( textWidth( text, limit[ 1 ] ) <= limit[ 0 ] ) {
			return { text: text, cut: false };
		}

		var kept = fitting( text.split( ' ' ), ' ', limit[ 0 ], limit[ 1 ] );
		if ( '' === kept ) {
			// One long word: as many characters as fit.
			kept = fitting( Array.from( text ), '', limit[ 0 ], limit[ 1 ] );
		}

		return { text: kept.replace( /[\s,.;:–—-]+$/, '' ) + ' …', cut: true };
	}

	/** Text without tags and entities, on one line, as Simple_SEO_Variables::plain() makes it. */
	function plain( value ) {
		var parsed = new DOMParser().parseFromString( '<body>' + String( null == value ? '' : value ), 'text/html' );

		return ( parsed.body.textContent || '' ).replace( /\s+/g, ' ' ).trim();
	}

	/** A template filled as Simple_SEO_Variables::replace() fills it. */
	function fillTemplate( template, values, separator ) {
		if ( '' === template.trim() ) {
			return '';
		}

		var text = template.replace( /\{([a-z][a-z0-9_]*)\}/g, function ( match, name ) {
			if ( ! Object.prototype.hasOwnProperty.call( values, name ) ) {
				return match;
			}
			if ( 'sep' === name ) {
				return SEPARATOR_MARK;
			}

			return String( values[ name ] ).split( SEPARATOR_MARK ).join( '' );
		} );

		text = text.replace( /\s+/g, ' ' );
		// Separators with nothing between them collapse to one; none at the start or the end.
		text = text.replace( new RegExp( SEPARATOR_MARK + '(?:\\s*' + SEPARATOR_MARK + ')+', 'g' ), SEPARATOR_MARK );
		text = text.replace( new RegExp( '^[\\s' + SEPARATOR_MARK + ']+|[\\s' + SEPARATOR_MARK + ']+$', 'g' ), '' );

		return text.split( SEPARATOR_MARK ).join( separator ).trim();
	}

	/** "https://example.com › blog › post", as search engines show an address. */
	function addressParts( url ) {
		var parsed;
		try {
			parsed = new URL( url );
		} catch ( error ) {
			return [ url ];
		}

		return [ parsed.origin ].concat( parsed.pathname.split( '/' ).filter( Boolean ).map( function ( segment ) {
			try {
				return decodeURIComponent( segment );
			} catch ( error ) {
				return segment;
			}
		} ) );
	}

	/** The block editor's data, on its screens. */
	function blockEditor() {
		var data   = window.wp && window.wp.data;
		var select = data && 'function' === typeof data.select ? data.select( 'core/editor' ) : null;

		return select && 'function' === typeof select.getEditedPostAttribute && document.body.classList.contains( 'block-editor-page' ) ? select : null;
	}

	function fieldValue( id ) {
		var element = document.getElementById( id );

		return element ? element.value : null;
	}

	/** What the form has now; whatever this screen has no field for stays as printed. */
	function readForm( data ) {
		var source = {
			seoTitle: fieldValue( 'simple-seo-field-title' ),
			seoDescription: fieldValue( 'simple-seo-field-description' ),
			index: fieldValue( 'simple-seo-field-index' ),
			url: null
		};
		var block = 'post' === data.kind ? blockEditor() : null;

		if ( 'term' === data.kind ) {
			source.title   = fieldValue( 'name' );
			source.excerpt = fieldValue( 'description' );
			source.slug    = fieldValue( 'slug' );
		} else if ( block ) {
			source.title   = block.getEditedPostAttribute( 'title' );
			source.excerpt = block.getEditedPostAttribute( 'excerpt' );
			source.slug    = block.getEditedPostAttribute( 'slug' );
			source.url     = 'function' === typeof block.getPermalink ? block.getPermalink() : null;
		} else {
			source.title   = fieldValue( 'title' );
			source.excerpt = fieldValue( 'excerpt' );
			source.slug    = fieldValue( 'post_name' );
			// The classic editor prints the address the post has or will have, the slug as typed.
			var shown = document.querySelector( '#sample-permalink a' );
			source.url = shown && /^https?:\/\//.test( shown.textContent.trim() ) ? shown.textContent.trim() : null;
		}

		[ 'title', 'excerpt', 'slug' ].forEach( function ( key ) {
			if ( null == source[ key ] ) {
				source[ key ] = data.raw[ key ];
			}
		} );

		return source;
	}

	function snippetNote( data, which, text, cut ) {
		var count = Array.from( text ).length;
		var name  = which + ( '' === text ? 'None' : ( cut ? 'Cut' : ( count < SHORT[ which ] ? 'Short' : 'Fits' ) ) );
		var note  = document.createElement( 'span' );

		note.textContent = data.l10n[ name ].replace( '%s', String( count ) );
		// No title of ours leaves the theme's: nothing to warn about.
		if ( /(Cut|Short)$/.test( name ) || 'descriptionNone' === name ) {
			note.className = 'is-warning';
		}

		return note;
	}

	function renderSnippet( state ) {
		var data    = state.data;
		var source  = readForm( data );
		var initial = state.initial;
		var changed = source.title !== initial.title || source.excerpt !== initial.excerpt;

		var values = Object.assign( {}, data.values, { title: plain( source.title ) } );
		if ( 'term' === data.kind ) {
			values.excerpt = plain( source.excerpt );
		} else if ( data.excerptField && ! data.protected ) {
			values.excerpt = plain( source.excerpt ) || data.excerptFromText;
		}
		// The chips of the fields show the same values.
		document.dispatchEvent( new CustomEvent( 'simple-seo-values', { detail: { title: values.title, excerpt: values.excerpt } } ) );

		var texts = {};
		[ 'title', 'description' ].forEach( function ( which ) {
			var key = 'seo' + which.charAt( 0 ).toUpperCase() + which.slice( 1 );
			var own = null !== source[ key ] ? source[ key ] : data.own[ which ];
			texts[ which ] = changed || source[ key ] !== initial[ key ]
				? fillTemplate( '' !== own.trim() ? own : data.templates[ which ], values, data.separator )
				: data[ which ];
		} );

		var noindex = data.noindex;
		if ( null !== source.index && source.index !== initial.index ) {
			noindex = 'noindex' === source.index || ( 'index' === source.index ? ! data.public : data.typeNoindex );
		}

		var url   = source.url || data.url || data.home;
		var parts = addressParts( url );
		if ( 'term' === data.kind && source.slug !== data.raw.slug && '' !== source.slug.trim() ) {
			var at = parts.lastIndexOf( data.raw.slug );
			if ( at > 0 ) {
				parts[ at ] = source.slug.trim().toLowerCase().replace( /\s+/g, '-' );
			}
		}

		lastSnippet = { title: texts.title, description: texts.description, url: url };

		var limits      = LIMITS[ state.view ];
		// Without a title of ours search engines show the theme's: close to the post's own title.
		var title       = fit( texts.title || plain( source.title ), limits.title );
		var description = fit( texts.description, limits.description );

		state.elements.title.textContent       = title.text;
		state.elements.description.textContent = description.text;
		state.elements.url.textContent         = parts.join( ' › ' );
		state.elements.noindex.hidden          = ! noindex;
		state.root.classList.toggle( 'is-noindex', noindex );

		state.elements.notes.textContent = '';
		state.elements.notes.appendChild( snippetNote( data, 'title', texts.title, title.cut ) );
		state.elements.notes.appendChild( snippetNote( data, 'description', texts.description, description.cut ) );

		var now = {
			values: values,
			separator: data.separator,
			texts: texts,
			pageTitle: plain( source.title ),
			changed: changed || source.seoTitle !== initial.seoTitle || source.seoDescription !== initial.seoDescription
		};
		shares.forEach( function ( share ) {
			renderShare( share, now );
		} );
	}

	/*
	 * How a shared link looks on Facebook and on X (Simple_SEO_Share), redone with the search result
	 * preview from its values: the fields for social networks, else the SEO title and description;
	 * the image of the field, else the featured image, else the one of the kind of page or the
	 * default one. Until something changes it shows what PHP printed (the filter of the image too).
	 */
	var shares = [];
	var redraw = function () {};

	function shareImage( info ) {
		return info && info.url ? { url: String( info.url ), width: parseInt( info.width, 10 ) || 0, height: parseInt( info.height, 10 ) || 0 } : null;
	}

	/** The image of the field: as saved, or as just chosen in the media library. */
	function ownImageNow( data ) {
		var input = document.getElementById( 'simple-seo-field-og_image' );
		var id    = input ? parseInt( input.value, 10 ) || 0 : data.own.image;
		if ( id === data.own.image ) {
			return { id: id, info: data.ownImage };
		}
		var chosen = null;
		try {
			chosen = JSON.parse( input.getAttribute( 'data-simple-seo-image' ) || 'null' );
		} catch ( error ) {
			chosen = null;
		}

		return { id: id, info: shareImage( chosen ) };
	}

	/** The featured image: in the store of the block editor, or in the box of the classic one. */
	function featuredImageNow( data ) {
		var block = 'term' === data.kind ? null : blockEditor();
		var id;
		if ( block ) {
			id = parseInt( block.getEditedPostAttribute( 'featured_media' ), 10 ) || 0;
			if ( id === data.featured ) {
				return { id: id, info: data.featuredImage };
			}
			var core  = window.wp.data.select( 'core' );
			var media = id && core && 'function' === typeof core.getMedia ? core.getMedia( id ) : null;
			if ( id && ! media ) {
				// Asked for; the store announces it once it comes.
				return { id: id, info: null, loading: true };
			}
			var details = ( media && media.media_details ) || {};
			var shown   = ( details.sizes && ( details.sizes.large || details.sizes.full ) ) || {};

			return { id: id, info: media ? shareImage( { url: shown.source_url || media.source_url, width: details.width, height: details.height } ) : null };
		}

		var input = document.getElementById( '_thumbnail_id' );
		if ( ! input ) {
			return { id: data.featured, info: data.featuredImage };
		}
		id = Math.max( 0, parseInt( input.value, 10 ) || 0 );
		if ( id === data.featured ) {
			return { id: id, info: data.featuredImage };
		}
		// The media library knows the image just chosen, with its size; else the picture in the box.
		var model  = id && window.wp && window.wp.media && 'function' === typeof window.wp.media.attachment ? window.wp.media.attachment( id ) : null;
		var chosen = model && model.get( 'url' ) ? model.attributes : null;
		if ( chosen ) {
			var sizes = chosen.sizes || {};

			return { id: id, info: shareImage( { url: ( sizes.large || sizes.full || chosen ).url, width: chosen.width, height: chosen.height } ) };
		}
		var image = document.querySelector( '#postimagediv img' );

		return { id: id, info: id && image ? shareImage( { url: image.currentSrc || image.src } ) : null };
	}

	/** A number as the admin's language writes it, as PHP does: 1 600 in Ukrainian, 1,600 in English. */
	function shareNumber( value ) {
		try {
			return value.toLocaleString( document.documentElement.lang || undefined );
		} catch ( error ) {
			return String( value );
		}
	}

	function shareNote( data, from, image ) {
		var note = document.createElement( 'span' );
		if ( ! image || '' === from ) {
			note.className   = 'is-warning';
			note.textContent = data.l10n.none;
			return note;
		}
		var text = data.l10n[ from ] || '';
		if ( image.width && image.height ) {
			var small = image.width < SHARE_SMALL[ 0 ] || image.height < SHARE_SMALL[ 1 ];
			var size  = ( small ? data.l10n.small : data.l10n.size ).replace( '%1$s', shareNumber( image.width ) ).replace( '%2$s', shareNumber( image.height ) );
			text += ' ' + size;
			if ( small ) {
				note.className = 'is-warning';
			}
		}
		note.textContent = text;

		return note;
	}

	function renderShare( share, now ) {
		var data     = share.data;
		var form     = { title: fieldValue( 'simple-seo-field-og_title' ), description: fieldValue( 'simple-seo-field-og_description' ) };
		var own      = ownImageNow( data );
		var featured = featuredImageNow( data );
		var initial  = share.initial;
		var changed  = now.changed || form.title !== initial.title || form.description !== initial.description || own.id !== initial.own || featured.id !== initial.featured;

		// Nothing changed: what PHP printed, the image a theme or a plugin chose included.
		var title       = data.title;
		var description = data.description;
		var image       = data.image;
		var from        = data.from;
		if ( changed ) {
			var ownTitle       = null !== form.title ? form.title : data.own.title;
			var ownDescription = null !== form.description ? form.description : data.own.description;
			title       = '' !== ownTitle.trim() ? fillTemplate( ownTitle, now.values, now.separator ) : now.texts.title;
			description = '' !== ownDescription.trim() ? fillTemplate( ownDescription, now.values, now.separator ) : now.texts.description;

			if ( own.id ) {
				image = own.info;
				from  = 'own';
			} else if ( featured.id && ! data.protected ) {
				// A featured image still asked for: the last one shown stays till it comes.
				image = featured.loading ? share.image : featured.info;
				from  = featured.loading ? share.from : 'featured';
			} else {
				image = data.fallback;
				from  = data.fallbackFrom;
			}
		}
		share.image = image;
		share.from  = image ? from : '';
		// Without a title of ours the networks take the page's own.
		title = title || now.pageTitle;

		Array.prototype.forEach.call( share.root.querySelectorAll( '[data-simple-seo-part]' ), function ( part ) {
			var which = part.getAttribute( 'data-simple-seo-part' );
			if ( 'image' === which ) {
				if ( image && part.getAttribute( 'src' ) !== image.url ) {
					part.setAttribute( 'src', image.url );
				}
			} else if ( 'title' === which ) {
				part.textContent = title;
			} else if ( 'description' === which ) {
				part.textContent = description;
			} else if ( 'from' === which ) {
				part.textContent = data.l10n.from.replace( '%s', data.domain );
			}
		} );
		share.root.classList.toggle( 'has-image', !! image );
		share.notes.textContent = '';
		share.notes.appendChild( shareNote( data, share.from, image ) );
	}

	function initShare( root ) {
		var data;
		try {
			data = JSON.parse( root.getAttribute( 'data-simple-seo-share' ) );
		} catch ( error ) {
			return;
		}
		data.kind = root.closest( '.simple-seo-share-row' ) ? 'term' : 'post';

		var share = { root: root, data: data, image: data.image, from: data.from, notes: root.querySelector( '.simple-seo-share-notes' ) };
		share.initial = {
			title: fieldValue( 'simple-seo-field-og_title' ),
			description: fieldValue( 'simple-seo-field-og_description' ),
			own: ownImageNow( data ).id,
			featured: featuredImageNow( data ).id
		};
		shares.push( share );

		var views = root.querySelector( '.simple-seo-snippet-views' );
		views.hidden = false;
		views.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-simple-seo-network]' );
			if ( ! button ) {
				return;
			}
			var network = button.getAttribute( 'data-simple-seo-network' );
			Array.prototype.forEach.call( views.querySelectorAll( 'button' ), function ( other ) {
				other.setAttribute( 'aria-pressed', String( other === button ) );
			} );
			root.querySelector( '.simple-seo-share-facebook' ).hidden = 'facebook' !== network;
			root.querySelector( '.simple-seo-share-x' ).hidden        = 'x' !== network;
		} );

		// The featured image: the block editor keeps it in its store, the classic one rewrites its box.
		if ( 'post' === data.kind && window.wp && window.wp.data && 'function' === typeof window.wp.data.subscribe ) {
			var last = '';
			window.wp.data.subscribe( function () {
				if ( ! blockEditor() ) {
					return;
				}
				var image = featuredImageNow( data );
				var now   = JSON.stringify( [ image.id, image.info ? image.info.url : '', !! image.loading ] );
				if ( now !== last ) {
					last = now;
					redraw();
				}
			} );
		}
		var box = document.getElementById( 'postimagediv' );
		if ( box && window.MutationObserver ) {
			new MutationObserver( function () {
				redraw();
			} ).observe( box, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'value', 'src' ] } );
		}
	}

	function initSnippet( root ) {
		var data;
		try {
			data = JSON.parse( root.getAttribute( 'data-simple-seo-snippet' ) );
		} catch ( error ) {
			return;
		}

		var state = {
			root: root,
			data: data,
			view: 'desktop',
			elements: {
				title: root.querySelector( '.simple-seo-snippet-title' ),
				description: root.querySelector( '.simple-seo-snippet-description' ),
				url: root.querySelector( '.simple-seo-snippet-url' ),
				noindex: root.querySelector( '.simple-seo-snippet-noindex' ),
				notes: root.querySelector( '.simple-seo-snippet-notes' )
			}
		};
		state.initial = readForm( data );

		var waiting = false;
		function schedule() {
			if ( waiting ) {
				return;
			}
			waiting = true;
			window.setTimeout( function () {
				waiting = false;
				renderSnippet( state );
			}, 60 );
		}

		var views = root.querySelector( '.simple-seo-snippet-views' );
		views.hidden = false;
		views.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-simple-seo-view]' );
			if ( ! button ) {
				return;
			}
			state.view = button.getAttribute( 'data-simple-seo-view' );
			Array.prototype.forEach.call( views.querySelectorAll( 'button' ), function ( other ) {
				other.setAttribute( 'aria-pressed', String( other === button ) );
			} );
			root.classList.toggle( 'is-mobile', 'mobile' === state.view );
			renderSnippet( state );
		} );

		document.addEventListener( 'input', schedule );
		document.addEventListener( 'change', schedule );

		// The classic editor rewrites the address once the slug is edited.
		var slugBox = document.getElementById( 'edit-slug-box' );
		if ( slugBox && window.MutationObserver ) {
			new MutationObserver( schedule ).observe( slugBox, { childList: true, subtree: true, characterData: true } );
		}

		// The block editor keeps the title, the excerpt and the address in its store: redo the card
		// only when one of them changes, not on every keystroke in the text.
		if ( 'post' === data.kind && window.wp && window.wp.data && 'function' === typeof window.wp.data.subscribe ) {
			var last = '';
			window.wp.data.subscribe( function () {
				var block = blockEditor();
				if ( ! block ) {
					return;
				}
				var now = JSON.stringify( [ block.getEditedPostAttribute( 'title' ), block.getEditedPostAttribute( 'excerpt' ), 'function' === typeof block.getPermalink ? block.getPermalink() : '' ] );
				if ( now !== last ) {
					last = now;
					schedule();
				}
			} );
		}

		redraw = schedule;
		renderSnippet( state );
	}

	// The cards of shared links first: the search result preview hands them its values as it draws.
	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-share]' ), initShare );
	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-snippet]' ), initSnippet );

	/*
	 * The content analysis (Simple_SEO_Analysis), SEO and readability: redone through its REST route
	 * a moment after the text, the keyphrases, the title or the description change; the server's
	 * checks are drawn as they come.
	 */
	function editorContent() {
		var block = blockEditor();
		if ( block && 'function' === typeof block.getEditedPostContent ) {
			return block.getEditedPostContent();
		}

		var classic = window.tinymce && 'function' === typeof window.tinymce.get ? window.tinymce.get( 'content' ) : null;
		if ( classic && ! classic.isHidden() ) {
			return classic.getContent();
		}

		return fieldValue( 'content' );
	}

	function initAnalysis( root ) {
		var data;
		try {
			data = JSON.parse( root.getAttribute( 'data-simple-seo-analysis' ) );
		} catch ( error ) {
			return;
		}

		var seo     = root.querySelector( '[data-part="seo"]' );
		var reading = root.querySelector( '[data-part="readability"]' );
		var links   = root.querySelector( '[data-part="links"]' );
		var failed  = root.querySelector( '.simple-seo-analysis-error' );
		var sent    = null;
		var timer   = null;
		var running = false;

		function payload() {
			var body = {
				keyphrase: fieldValue( 'simple-seo-field-keyphrase' ),
				keyphrases: fieldValue( 'simple-seo-field-keyphrases' ),
				content: editorContent()
			};
			if ( lastSnippet ) {
				body.title       = lastSnippet.title;
				body.description = lastSnippet.description;
				body.url         = lastSnippet.url;
			}
			// What this screen has no field for, the server takes as saved.
			Object.keys( body ).forEach( function ( key ) {
				if ( null == body[ key ] ) {
					delete body[ key ];
				}
			} );

			return JSON.stringify( body );
		}

		// One part of the panel: its score and its checks.
		function drawPart( part, result, heading ) {
			var score = part.querySelector( '.simple-seo-analysis-score' );
			var list  = part.querySelector( '.simple-seo-analysis-checks' );
			score.className = 'simple-seo-analysis-score is-' + result.rating;
			score.firstChild.textContent = heading;
			list.textContent = '';
			result.checks.forEach( function ( check ) {
				var item = document.createElement( 'li' );
				item.className   = 'is-' + check.status;
				item.textContent = check.text;
				list.appendChild( item );
			} );
		}

		// The suggestions of internal links: a page, and the words of the text that name it.
		function drawLinks( items ) {
			if ( ! links || ! Array.isArray( items ) ) {
				return;
			}
			var list = links.querySelector( '.simple-seo-analysis-links' );
			list.textContent = '';
			if ( ! items.length ) {
				var none = document.createElement( 'li' );
				none.className   = 'is-none';
				none.textContent = data.noLinks;
				list.appendChild( none );
				return;
			}
			items.forEach( function ( item ) {
				var row  = document.createElement( 'li' );
				var link = document.createElement( 'a' );
				var note = document.createElement( 'span' );
				link.href        = item.url;
				link.target      = '_blank';
				link.rel         = 'noopener';
				link.textContent = item.title;
				note.className   = 'description';
				note.textContent = data.quote.replace( '%s', item.phrase );
				row.appendChild( link );
				row.appendChild( document.createTextNode( ' ' ) );
				row.appendChild( note );
				list.appendChild( row );
			} );
		}

		function draw( result ) {
			drawPart( seo, result, data.score.replace( '%s', String( result.score ) ) );
			drawPart( reading, result.readability, 'none' === result.readability.rating ? data.unscored : data.readability.replace( '%s', String( result.readability.score ) ) );
			drawLinks( result.links );
			share( result );
		}

		// The panel of the block editor's sidebar (editor-panel.js) shows the same analysis: the last
		// one stays in window.simpleSeoAnalysis, and each new one is announced on the document.
		function share( result ) {
			window.simpleSeoAnalysis = result;
			if ( 'function' === typeof window.CustomEvent ) {
				document.dispatchEvent( new window.CustomEvent( 'simple-seo-analysis', { detail: result } ) );
			}
		}
		if ( data.result ) {
			share( data.result );
		}

		function send() {
			if ( running ) {
				soon( 500 );
				return;
			}
			var body = payload();
			if ( body === sent ) {
				return;
			}
			// A failed request is not repeated for the same text: the next change sends it again.
			sent    = body;
			running = true;
			window.fetch( data.url + ( -1 === data.url.indexOf( '?' ) ? '?' : '&' ) + '_locale=user', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
				body: body
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( String( response.status ) );
				}
				return response.json();
			} ).then( function ( result ) {
				failed.hidden = true;
				draw( result );
			} ).catch( function () {
				failed.hidden = false;
			} ).then( function () {
				running = false;
			} );
		}

		function soon( delay ) {
			window.clearTimeout( timer );
			timer = window.setTimeout( send, delay );
		}

		// The page came with the analysis of what it had then.
		sent = payload();
		document.addEventListener( 'input', function ( event ) {
			if ( event.target && /^simple-seo-field-(?:keyphrases?|title|description)$/.test( event.target.id ) ) {
				soon( 800 );
			}
		} );
		// The text of the editors changes without events of their own: look every few seconds.
		window.setInterval( function () {
			soon( 0 );
		}, 3000 );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-analysis]' ), initAnalysis );

	/*
	 * AI (Simple_SEO_AI): the button next to the SEO title, the meta description and the focus
	 * keyphrase sends what the editor has now; one variant goes into the field, as if typed there,
	 * of more the editor chooses one.
	 */
	function aiRequest( data ) {
		var body = {
			object: data.object,
			id: data.id,
			field: data.field,
			value: fieldValue( data.target ),
			keyphrase: fieldValue( 'simple-seo-field-keyphrase' )
		};
		var block = 'post' === data.object ? blockEditor() : null;

		if ( 'term' === data.object ) {
			body.title   = fieldValue( 'name' );
			body.excerpt = fieldValue( 'description' );
		} else {
			body.title   = block ? block.getEditedPostAttribute( 'title' ) : fieldValue( 'title' );
			body.excerpt = block ? block.getEditedPostAttribute( 'excerpt' ) : fieldValue( 'excerpt' );
			body.content = editorContent();
		}
		// What this screen has no field for, the server takes as saved.
		Object.keys( body ).forEach( function ( key ) {
			if ( null == body[ key ] ) {
				delete body[ key ];
			}
		} );

		return JSON.stringify( body );
	}

	function aiPut( field, value ) {
		field.value = value;
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	function initAI( root ) {
		var data;
		try {
			data = JSON.parse( root.getAttribute( 'data-simple-seo-ai' ) );
		} catch ( error ) {
			return;
		}

		var button = root.querySelector( '.simple-seo-ai-button' );
		var status = root.querySelector( '.simple-seo-ai-status' );
		var list   = root.querySelector( '.simple-seo-ai-variants' );

		function offer( field, variants ) {
			var heading = document.createElement( 'span' );
			heading.className   = 'simple-seo-ai-choose';
			heading.textContent = data.choose;
			list.appendChild( heading );

			variants.forEach( function ( variant ) {
				var option = document.createElement( 'button' );
				option.type        = 'button';
				option.className   = 'button simple-seo-ai-variant';
				option.textContent = variant.shown;
				option.title       = variant.value;
				if ( ! variant.fits ) {
					var note = document.createElement( 'span' );
					note.className   = 'simple-seo-ai-long';
					note.textContent = ' — ' + data.long;
					option.appendChild( note );
				}
				option.addEventListener( 'click', function () {
					aiPut( field, variant.value );
					list.hidden      = true;
					list.textContent = '';
					field.focus();
				} );
				list.appendChild( option );
			} );
			list.hidden = false;
		}

		button.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			var field = document.getElementById( data.target );
			if ( ! field ) {
				return;
			}

			button.disabled    = true;
			status.textContent = data.working;
			list.hidden        = true;
			list.textContent   = '';
			window.fetch( data.url + ( -1 === data.url.indexOf( '?' ) ? '?' : '&' ) + '_locale=user', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
				body: aiRequest( data )
			} ).then( function ( response ) {
				return response.json().catch( function () {
					return null;
				} ).then( function ( result ) {
					if ( ! response.ok || ! result || ! Array.isArray( result.variants ) || ! result.variants.length ) {
						// The server says what went wrong; a page of errors says nothing to the editor.
						throw { text: result && 'string' === typeof result.message ? result.message : data.failed };
					}
					return result.variants;
				} );
			} ).then( function ( variants ) {
				status.textContent = '';
				if ( 1 === variants.length ) {
					aiPut( field, variants[ 0 ].value );
				} else {
					offer( field, variants );
				}
			} ).catch( function ( error ) {
				status.textContent = error && error.text ? error.text : data.failed;
			} ).then( function () {
				button.disabled = false;
			} );
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-ai]' ), initAI );

	/*
	 * Search Console in the SEO box (Simple_SEO_Search_Console): the data of the post come after the
	 * editor has opened, so Google's answer never holds it up. The server sends them escaped.
	 */
	function initSearchConsole( root ) {
		var data;
		try {
			data = JSON.parse( root.getAttribute( 'data-simple-seo-gsc' ) );
		} catch ( error ) {
			return;
		}

		var body = root.querySelector( '.simple-seo-gsc-body' );
		// _locale=user counts only for a request that asks for JSON: the numbers and dates come in the user's language.
		window.fetch( data.url + ( -1 === data.url.indexOf( '?' ) ? '?' : '&' ) + '_locale=user', {
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'X-WP-Nonce': data.nonce }
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( String( response.status ) );
			}
			return response.json();
		} ).then( function ( result ) {
			if ( 'string' !== typeof result.html ) {
				throw new Error( 'html' );
			}
			body.innerHTML = result.html;
		} ).catch( function () {
			body.textContent = '';
			var message = document.createElement( 'p' );
			message.className   = 'simple-seo-gsc-error';
			message.textContent = data.failed;
			body.appendChild( message );
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-gsc]' ), initSearchConsole );

	/*
	 * Bulk editing (Simple_SEO_Bulk): the rows changed are saved together through the REST route,
	 * without reloading the page; each row then shows what the page has now.
	 */
	function initBulk( root ) {
		var data;
		try {
			data = JSON.parse( root.getAttribute( 'data-simple-seo-bulk' ) );
		} catch ( error ) {
			return;
		}

		var buttons = root.querySelectorAll( '.simple-seo-bulk-save' );
		var status  = root.querySelector( '.simple-seo-bulk-status' );
		var changed = {};
		var running = false;

		function key( row ) {
			return row.getAttribute( 'data-object' ) + ':' + row.getAttribute( 'data-id' );
		}

		function values( row ) {
			var item = { object: row.getAttribute( 'data-object' ), id: parseInt( row.getAttribute( 'data-id' ), 10 ) };
			Array.prototype.forEach.call( row.querySelectorAll( '[data-field]:not([disabled])' ), function ( field ) {
				item[ field.getAttribute( 'data-field' ) ] = field.value;
			} );

			return item;
		}

		function update() {
			var count = Object.keys( changed ).length;
			Array.prototype.forEach.call( buttons, function ( button ) {
				button.disabled = running || 0 === count;
			} );
			if ( ! running && count ) {
				status.textContent = data.unsaved + ' ' + count;
			}
		}

		function show( row, item ) {
			var error = row.querySelector( '.simple-seo-bulk-error' );
			error.hidden      = ! item.error;
			error.textContent = item.error || '';
			if ( item.error ) {
				return;
			}
			Object.keys( item.now ).forEach( function ( name ) {
				var now = row.querySelector( '[data-now="' + name + '"]' );
				if ( now ) {
					now.textContent = item.now[ name ] ? data.now.replace( '%s', item.now[ name ] ) : data.none;
				}
			} );
		}

		function save() {
			var rows = Object.keys( changed ).map( function ( name ) {
				return changed[ name ];
			} );
			if ( running || ! rows.length ) {
				return;
			}

			var sent = rows.map( values );
			running = true;
			status.textContent = data.saving;
			update();
			window.fetch( data.url + ( -1 === data.url.indexOf( '?' ) ? '?' : '&' ) + '_locale=user', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
				body: JSON.stringify( { items: sent } )
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( String( response.status ) );
				}
				return response.json();
			} ).then( function ( result ) {
				var done = 0;
				result.items.forEach( function ( item, index ) {
					var row = rows[ index ];
					show( row, item );
					// A row typed into again while it was saved stays changed.
					if ( ! item.error && JSON.stringify( values( row ) ) === JSON.stringify( sent[ index ] ) ) {
						delete changed[ key( row ) ];
						row.classList.remove( 'is-changed' );
						done++;
					}
				} );
				status.textContent = data.saved.replace( '%s', String( done ) );
			} ).catch( function () {
				status.textContent = data.failed;
			} ).then( function () {
				running = false;
				update();
			} );
		}

		root.addEventListener( 'input', function ( event ) {
			var row = event.target && event.target.closest ? event.target.closest( 'tr[data-id]' ) : null;
			if ( row && event.target.hasAttribute( 'data-field' ) ) {
				changed[ key( row ) ] = row;
				row.classList.add( 'is-changed' );
				update();
			}
		} );
		Array.prototype.forEach.call( buttons, function ( button ) {
			button.addEventListener( 'click', save );
		} );
		// Images: the empty alt texts take the text of their names, changed but not saved yet.
		var suggest = root.querySelector( '.simple-seo-bulk-suggest' );
		if ( suggest ) {
			suggest.addEventListener( 'click', function () {
				Array.prototype.forEach.call( root.querySelectorAll( 'input[data-field="alt"][data-suggest]:not([disabled])' ), function ( field ) {
					if ( '' === field.value.trim() ) {
						field.value = field.getAttribute( 'data-suggest' );
						field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
					}
				} );
			} );
		}
		// Images: the empty alt texts written by the AI, one image after another, changed but not
		// saved yet.
		var ai = root.querySelector( '.simple-seo-bulk-ai' );
		if ( ai && data.ai ) {
			ai.addEventListener( 'click', function () {
				var fields = Array.prototype.filter.call( root.querySelectorAll( 'input[data-field="alt"]:not([disabled])' ), function ( field ) {
					return '' === field.value.trim();
				} );
				var done = 0;

				function next( index ) {
					if ( index >= fields.length ) {
						ai.disabled        = false;
						status.textContent = fields.length ? data.ai.done.replace( '%s', String( done ) ) : data.ai.none;
						return;
					}
					var field = fields[ index ];
					var row   = field.closest( 'tr[data-id]' );
					var error = row.querySelector( '.simple-seo-bulk-error' );
					status.textContent = data.ai.working.replace( '%1$s', String( index + 1 ) ).replace( '%2$s', String( fields.length ) );
					window.fetch( data.ai.url + ( -1 === data.ai.url.indexOf( '?' ) ? '?' : '&' ) + '_locale=user', {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': data.nonce },
						body: JSON.stringify( { id: parseInt( row.getAttribute( 'data-id' ), 10 ) } )
					} ).then( function ( response ) {
						return response.json().catch( function () {
							return null;
						} ).then( function ( result ) {
							if ( ! response.ok || ! result || 'string' !== typeof result.alt ) {
								throw { text: result && 'string' === typeof result.message ? result.message : data.ai.failed };
							}
							return result.alt;
						} );
					} ).then( function ( alt ) {
						error.hidden = true;
						// Typed into meanwhile: what was typed stays.
						if ( '' === field.value.trim() ) {
							field.value = alt;
							field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
							done++;
						}
					} ).catch( function ( problem ) {
						error.hidden      = false;
						error.textContent = problem && problem.text ? problem.text : data.ai.failed;
					} ).then( function () {
						next( index + 1 );
					} );
				}

				ai.disabled = true;
				next( 0 );
			} );
		}
		// Leaving with changes not saved asks first.
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( Object.keys( changed ).length ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-bulk]' ), initBulk );

	// Local SEO: the coordinates, map, price range and hours are shown for a local business only.
	var localType = document.querySelector( '[data-simple-seo-local-type]' );
	if ( localType ) {
		localType.addEventListener( 'change', function () {
			var option = localType.options[ localType.selectedIndex ];
			var local  = option && '1' === option.getAttribute( 'data-local' );
			Array.prototype.forEach.call( document.querySelectorAll( '.simple-seo-local-only' ), function ( element ) {
				element.hidden = ! local;
			} );
		} );
	}

	// Settings: the sub-tabs switch without a reload. Every part stays in the form, so saving loses
	// no field of another; the address and the page that saving returns to name the sub-tab shown.
	var subtabs = document.querySelector( '.simple-seo-subtabs' );
	if ( subtabs ) {
		var showSection = function ( id ) {
			Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-section]' ), function ( section ) {
				section.hidden = section.getAttribute( 'data-simple-seo-section' ) !== id;
			} );
			Array.prototype.forEach.call( subtabs.querySelectorAll( '[data-simple-seo-subtab]' ), function ( link ) {
				var on = link.getAttribute( 'data-simple-seo-subtab' ) === id;
				link.classList.toggle( 'nav-tab-active', on );
				if ( on ) {
					link.setAttribute( 'aria-current', 'page' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );

			var address = new URL( window.location.href );
			address.searchParams.set( 'section', id );
			address.searchParams.delete( 'settings-updated' );
			window.history.replaceState( null, '', address );
			Array.prototype.forEach.call( document.querySelectorAll( 'input[name="_wp_http_referer"]' ), function ( input ) {
				var back = new URL( input.value, window.location.href );
				back.searchParams.set( 'section', id );
				input.value = back.pathname + back.search;
			} );
		};

		subtabs.addEventListener( 'click', function ( event ) {
			var link = event.target.closest( '[data-simple-seo-subtab]' );
			if ( link ) {
				event.preventDefault();
				showSection( link.getAttribute( 'data-simple-seo-subtab' ) );
			}
		} );

		// A field the browser will not take, on a sub-tab not shown: show that sub-tab.
		document.addEventListener( 'invalid', function ( event ) {
			var section = event.target.closest ? event.target.closest( '[data-simple-seo-section]' ) : null;
			if ( section && section.hidden ) {
				showSection( section.getAttribute( 'data-simple-seo-section' ) );
			}
		}, true );
	}

	// On a phone the menu of the settings is a list: choosing opens the tab.
	var jump = document.querySelector( '[data-simple-seo-jump]' );
	if ( jump ) {
		var go = jump.form.querySelector( '[data-simple-seo-jump-go]' );
		if ( go ) {
			go.hidden = true;
		}
		jump.addEventListener( 'change', function () {
			jump.form.submit();
		} );
	}

	// Settings: the groups of the menu fold, and WordPress's user settings keep which are folded (the
	// page opens them so; the group of the tab shown stays open).
	Array.prototype.forEach.call( document.querySelectorAll( '[data-simple-seo-group]' ), function ( group ) {
		group.addEventListener( 'toggle', function () {
			if ( ! window.getUserSetting || ! window.setUserSetting || ! window.deleteUserSetting ) {
				return;
			}
			var id     = group.getAttribute( 'data-simple-seo-group' );
			var closed = String( window.getUserSetting( 'simple_seo_closed', '' ) ).split( '_' ).filter( function ( one ) {
				return '' !== one && one !== id;
			} );
			if ( ! group.open ) {
				closed.push( id );
			}
			if ( closed.length ) {
				window.setUserSetting( 'simple_seo_closed', closed.join( '_' ) );
			} else {
				window.deleteUserSetting( 'simple_seo_closed' );
			}
		} );
	} );

	// The SEO block of a post: an accordion, one section open at a time (the name of the details
	// does it in browsers that know it, this for the others); the open one remembered (none: 'none').
	var sections = Array.prototype.slice.call( document.querySelectorAll( '[data-simple-seo-section]' ) );
	sections.forEach( function ( section ) {
		section.addEventListener( 'toggle', function () {
			if ( section.open ) {
				sections.forEach( function ( other ) {
					if ( other !== section && other.open ) {
						other.open = false;
					}
				} );
			}
			if ( ! window.setUserSetting ) {
				return;
			}
			var open = sections.filter( function ( one ) {
				return one.open;
			} ).map( function ( one ) {
				return one.getAttribute( 'data-simple-seo-section' );
			} );
			window.setUserSetting( 'simple_seo_box', open.length ? open.join( '_' ) : 'none' );
		} );
	} );

	// Settings: the menu and the page stick to the top. One taller than the screen scrolls with the
	// page down to its end and stays there, and back up to its top. Whenever the direction changes, a
	// space above it in its column (--simple-seo-offset) holds it where it is and its sticky edge
	// changes, so the browser itself moves it as the page scrolls, without a script on each step.
	var sticky = Array.prototype.slice.call( document.querySelectorAll( '[data-simple-seo-sticky]' ) );
	if ( sticky.length && window.matchMedia ) {
		var wide  = window.matchMedia( '(min-width: 783px)' );
		var edge  = parseFloat( window.getComputedStyle( sticky[0] ).top ) || 48;
		var gap   = 16;
		var lastY = window.pageYOffset;
		var down  = true;

		var place = function () {
			var heights = sticky.map( function ( item ) {
				return item.offsetHeight;
			} );
			// Measure all first, then write: a write would move what is measured next.
			var plans = sticky.map( function ( item, index ) {
				var column = item.parentNode;
				var others = heights.filter( function ( height, other ) {
					return other !== index;
				} );
				var room   = others.length ? Math.max( 0, Math.max.apply( null, others ) - heights[ index ] ) : 0;
				var plan   = { column: column, item: item, offset: 0, top: '', bottom: '' };
				if ( ! wide.matches || ! room || heights[ index ] + edge + gap <= window.innerHeight ) {
					return plan;
				}
				plan.offset = Math.min( room, Math.max( 0, item.getBoundingClientRect().top - column.getBoundingClientRect().top ) );
				if ( down ) {
					plan.top    = ( window.innerHeight - gap - heights[ index ] ) + 'px';
					plan.bottom = 'auto';
				} else {
					plan.top    = 'auto';
					plan.bottom = ( window.innerHeight - edge - heights[ index ] ) + 'px';
				}
				return plan;
			} );
			plans.forEach( function ( plan ) {
				plan.column.style.setProperty( '--simple-seo-offset', plan.offset + 'px' );
				plan.item.style.top    = plan.top;
				plan.item.style.bottom = plan.bottom;
			} );
		};

		window.addEventListener( 'scroll', function () {
			var y = window.pageYOffset;
			if ( y === lastY ) {
				return;
			}
			var now = y > lastY;
			lastY   = y;
			if ( now !== down ) {
				down = now;
				place();
			}
		}, { passive: true } );
		window.addEventListener( 'resize', place );
		if ( window.ResizeObserver ) {
			// A group folded or opened, a sub-tab switched: the heights change.
			var watch = new window.ResizeObserver( place );
			sticky.forEach( function ( item ) {
				watch.observe( item );
			} );
		}
		place();
	}

	// The import goes on by itself, a request at a time; the button stays for a page that stops.
	var next = document.querySelector( '[data-simple-seo-continue]' );
	if ( next ) {
		window.setTimeout( function () {
			next.click();
		}, 300 );
	}
}() );
