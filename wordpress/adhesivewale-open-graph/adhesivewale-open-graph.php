<?php
/**
 * Plugin Name: Adhesivewale Open Graph
 * Description: Adds Open Graph, Twitter Card and meta-description tags so links to adhesivewale.in show a proper title, description, image and price when shared on WhatsApp, Facebook, LinkedIn, X and Google.
 * Version:     1.0.0
 * Author:      Adhesivewale
 * License:     GPL-2.0-or-later
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AW_Open_Graph {

	const OPT = 'aw_og_settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'conflict_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $l ) {
			array_unshift( $l, '<a href="' . esc_url( admin_url( 'options-general.php?page=aw-open-graph' ) ) . '">Settings</a>' );
			return $l;
		} );

		add_action( 'wp_head', array( __CLASS__, 'output' ), 1 );
		// Avoid duplicate tags from Jetpack while this plugin is in charge.
		add_filter( 'jetpack_enable_open_graph', array( __CLASS__, 'disable_jetpack_og' ), 99 );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'default_image'    => 0,   // attachment id, 1200x630 recommended
			'home_description' => '',
			'fb_app_id'        => '',
			'twitter_site'     => '',
			'meta_description' => 1,   // also print <meta name="description">
			'locale'           => 'en_IN',
		);
	}

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	/** Another SEO plugin that already prints Open Graph tags? Then stay quiet. */
	public static function conflicting_plugin() {
		$checks = array(
			'Yoast SEO'           => defined( 'WPSEO_VERSION' ),
			'Rank Math'           => class_exists( 'RankMath' ),
			'All in One SEO'      => defined( 'AIOSEO_VERSION' ),
			'SEOPress'            => defined( 'SEOPRESS_VERSION' ),
			'The SEO Framework'   => function_exists( 'the_seo_framework' ),
			'Slim SEO'            => defined( 'SLIM_SEO_VER' ),
		);
		foreach ( $checks as $name => $active ) {
			if ( $active ) {
				return $name;
			}
		}
		return '';
	}

	public static function disable_jetpack_og( $enabled ) {
		return self::conflicting_plugin() ? $enabled : false;
	}

	/* ------------------------------------------------------------------ */
	/* Tag building                                                        */
	/* ------------------------------------------------------------------ */

	/** Plain-text description, trimmed to $len characters on a word boundary. */
	public static function clean_text( $text, $len = 200 ) {
		$text = strip_shortcodes( (string) $text );
		$text = preg_replace( '/\[\/?[a-z0-9_\-]+[^\]]*\]/i', '', $text ); // leftover [shortcodes] of inactive plugins
		$text = wp_strip_all_tags( $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) > $len ) {
			$cut  = mb_substr( $text, 0, $len - 1 );
			$sp   = mb_strrpos( $cut, ' ' );
			$text = rtrim( ( $sp > $len * 0.6 ? mb_substr( $cut, 0, $sp ) : $cut ), " ,.;:-–" ) . '…';
		}
		return $text;
	}

	/** Image data for an attachment id: url, width, height, type, alt. */
	public static function image( $id ) {
		$id = (int) $id;
		if ( ! $id ) {
			return null;
		}
		// Use the original up to 1600px wide (1200x630 share images stay sharp);
		// bigger uploads use the "large" size so WhatsApp still shows them.
		$full = wp_get_attachment_image_src( $id, 'full' );
		$src  = ( $full && (int) $full[1] <= 1600 ) ? $full : wp_get_attachment_image_src( $id, 'large' );
		if ( ! $src ) {
			$src = $full;
		}
		if ( ! $src ) {
			return null;
		}
		$alt = trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		return array(
			'url'    => $src[0],
			'width'  => (int) $src[1],
			'height' => (int) $src[2],
			'type'   => (string) get_post_mime_type( $id ),
			'alt'    => $alt,
		);
	}

	private static function fallback_image() {
		$s = self::settings();
		if ( $s['default_image'] ) {
			return self::image( $s['default_image'] );
		}
		$logo = (int) get_theme_mod( 'custom_logo' );
		if ( $logo ) {
			return self::image( $logo );
		}
		$icon = (int) get_option( 'site_icon' );
		return $icon ? self::image( $icon ) : null;
	}

	private static function brand_of( $product_id ) {
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'brand', 'pa_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$terms = get_the_terms( $product_id, $tax );
				if ( $terms && ! is_wp_error( $terms ) ) {
					return $terms[0]->name;
				}
			}
		}
		return '';
	}

	/**
	 * Collect the tags for the current request.
	 *
	 * @return array list of [ attr, key, value ]
	 */
	public static function tags() {
		$s     = self::settings();
		$site  = get_bloginfo( 'name' );
		$title = wp_get_document_title();
		$desc  = '';
		$type  = 'website';
		$url   = '';
		$img   = null;
		$extra = array();

		if ( is_front_page() ) {
			$desc = '' !== trim( $s['home_description'] ) ? $s['home_description'] : get_bloginfo( 'description' );
			$url  = home_url( '/' );
			if ( is_page() ) {
				$img = self::image( get_post_thumbnail_id( get_queried_object_id() ) );
			}
		} elseif ( function_exists( 'is_product' ) && is_product() && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$type  = 'product';
				$title = $product->get_name();
				$desc  = $product->get_short_description() ? $product->get_short_description() : $product->get_description();
				$url   = get_permalink( $product->get_id() );
				$img   = self::image( $product->get_image_id() );
				$price = $product->get_price();
				if ( '' !== (string) $price ) {
					$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'INR';
					$amount   = number_format( (float) $price, 2, '.', '' );
					$extra[]  = array( 'property', 'product:price:amount', $amount );
					$extra[]  = array( 'property', 'product:price:currency', $currency );
					$extra[]  = array( 'property', 'og:price:amount', $amount );
					$extra[]  = array( 'property', 'og:price:currency', $currency );
					if ( $product->is_on_sale() && $product->get_regular_price() ) {
						$extra[] = array( 'property', 'product:original_price:amount', number_format( (float) $product->get_regular_price(), 2, '.', '' ) );
						$extra[] = array( 'property', 'product:original_price:currency', $currency );
					}
				}
				$avail   = $product->is_in_stock() ? 'in stock' : 'out of stock';
				$extra[] = array( 'property', 'product:availability', $avail );
				$extra[] = array( 'property', 'og:availability', $product->is_in_stock() ? 'instock' : 'oos' );
				$extra[] = array( 'property', 'product:condition', 'new' );
				if ( $product->get_sku() ) {
					$extra[] = array( 'property', 'product:retailer_item_id', $product->get_sku() );
				}
				$brand = self::brand_of( $product->get_id() );
				if ( '' !== $brand ) {
					$extra[] = array( 'property', 'product:brand', $brand );
				}
				if ( '' === trim( wp_strip_all_tags( (string) $desc ) ) ) {
					$desc = sprintf( 'Buy %s online at %s.', $title, $site );
				}
			}
		} elseif ( is_singular() ) {
			$post  = get_queried_object();
			$title = single_post_title( '', false );
			$desc  = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;
			$url   = get_permalink( $post );
			$img   = self::image( get_post_thumbnail_id( $post ) );
			if ( 'post' === get_post_type( $post ) ) {
				$type    = 'article';
				$extra[] = array( 'property', 'article:published_time', get_post_time( 'c', true, $post ) );
				$extra[] = array( 'property', 'article:modified_time', get_post_modified_time( 'c', true, $post ) );
				$cats    = get_the_category( $post->ID );
				if ( $cats && 'uncategorized' !== $cats[0]->slug ) {
					$extra[] = array( 'property', 'article:section', $cats[0]->name );
				}
			}
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term  = get_queried_object();
			$title = single_term_title( '', false );
			$desc  = term_description( $term );
			if ( '' === trim( wp_strip_all_tags( (string) $desc ) ) ) {
				$desc = sprintf( 'Shop %s at %s.', $title, $site );
			}
			$url   = get_term_link( $term );
			$thumb = (int) get_term_meta( $term->term_id, 'thumbnail_id', true ); // WooCommerce category image.
			$img   = $thumb ? self::image( $thumb ) : null;
		} elseif ( function_exists( 'is_shop' ) && is_shop() && function_exists( 'wc_get_page_id' ) ) {
			$shop  = wc_get_page_id( 'shop' );
			$title = get_the_title( $shop );
			$desc  = get_post_field( 'post_excerpt', $shop ) ? get_post_field( 'post_excerpt', $shop ) : sprintf( 'Shop all products at %s.', $site );
			$url   = get_permalink( $shop );
			$img   = self::image( get_post_thumbnail_id( $shop ) );
		} elseif ( is_home() ) {
			$page  = (int) get_option( 'page_for_posts' );
			$title = $page ? get_the_title( $page ) : $title;
			$url   = $page ? get_permalink( $page ) : home_url( '/' );
			$desc  = get_bloginfo( 'description' );
		} elseif ( is_author() ) {
			return array(); // Nothing useful to share; keeps author names out of tags.
		} else {
			return array(); // Search, 404, date archives: no tags.
		}

		if ( is_wp_error( $url ) || ! $url ) {
			$url = home_url( add_query_arg( array() ) );
		}
		if ( ! $img ) {
			$img = self::fallback_image();
		}
		$title = self::clean_text( $title, 95 );
		$og_d  = self::clean_text( $desc, 200 );
		$meta  = self::clean_text( $desc, 158 );

		$t   = array();
		$t[] = array( 'property', 'og:locale', $s['locale'] );
		$t[] = array( 'property', 'og:site_name', $site );
		$t[] = array( 'property', 'og:type', $type );
		$t[] = array( 'property', 'og:title', $title );
		if ( '' !== $og_d ) {
			$t[] = array( 'property', 'og:description', $og_d );
		}
		$t[] = array( 'property', 'og:url', $url );
		if ( $img ) {
			$t[] = array( 'property', 'og:image', $img['url'] );
			if ( 0 === strpos( $img['url'], 'https://' ) ) {
				$t[] = array( 'property', 'og:image:secure_url', $img['url'] );
			}
			if ( $img['width'] && $img['height'] ) {
				$t[] = array( 'property', 'og:image:width', (string) $img['width'] );
				$t[] = array( 'property', 'og:image:height', (string) $img['height'] );
			}
			if ( $img['type'] ) {
				$t[] = array( 'property', 'og:image:type', $img['type'] );
			}
			$t[] = array( 'property', 'og:image:alt', '' !== $img['alt'] ? $img['alt'] : $title );
		}
		$t = array_merge( $t, $extra );
		if ( '' !== trim( $s['fb_app_id'] ) ) {
			$t[] = array( 'property', 'fb:app_id', $s['fb_app_id'] );
		}

		$t[] = array( 'name', 'twitter:card', $img ? 'summary_large_image' : 'summary' );
		$t[] = array( 'name', 'twitter:title', $title );
		if ( '' !== $og_d ) {
			$t[] = array( 'name', 'twitter:description', $og_d );
		}
		if ( $img ) {
			$t[] = array( 'name', 'twitter:image', $img['url'] );
		}
		if ( '' !== trim( $s['twitter_site'] ) ) {
			$t[] = array( 'name', 'twitter:site', '@' . ltrim( trim( $s['twitter_site'] ), '@' ) );
		}

		if ( $s['meta_description'] && '' !== $meta ) {
			array_unshift( $t, array( 'name', 'description', $meta ) );
		}
		return apply_filters( 'aw_og_tags', $t );
	}

	public static function output() {
		if ( is_admin() || is_feed() || self::conflicting_plugin() ) {
			return;
		}
		$tags = self::tags();
		if ( ! $tags ) {
			return;
		}
		echo "\n<!-- Adhesivewale Open Graph -->\n";
		foreach ( $tags as $tag ) {
			list( $attr, $key, $value ) = $tag;
			if ( '' === (string) $value ) {
				continue;
			}
			$is_url = in_array( $key, array( 'og:url', 'og:image', 'og:image:secure_url', 'twitter:image' ), true );
			printf(
				'<meta %s="%s" content="%s" />' . "\n",
				'name' === $attr ? 'name' : 'property',
				esc_attr( $key ),
				$is_url ? esc_url( $value ) : esc_attr( $value )
			);
		}
		echo "<!-- / Adhesivewale Open Graph -->\n\n";
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_options_page( 'Open Graph', 'Open Graph (Sharing)', 'manage_options', 'aw-open-graph', array( __CLASS__, 'page' ) );
	}

	public static function register() {
		register_setting( 'aw_og', self::OPT, array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) ) );
	}

	public static function sanitize( $in ) {
		$in = is_array( $in ) ? $in : array();
		$locale = isset( $in['locale'] ) && preg_match( '/^[a-z]{2}_[A-Z]{2}$/', $in['locale'] ) ? $in['locale'] : 'en_IN';
		$img    = absint( $in['default_image'] ?? 0 );
		return array(
			'default_image'    => ( $img && wp_attachment_is_image( $img ) ) ? $img : 0,
			'home_description' => sanitize_textarea_field( $in['home_description'] ?? '' ),
			'fb_app_id'        => preg_replace( '/\D/', '', (string) ( $in['fb_app_id'] ?? '' ) ),
			'twitter_site'     => preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $in['twitter_site'] ?? '' ) ),
			'meta_description' => empty( $in['meta_description'] ) ? 0 : 1,
			'locale'           => $locale,
		);
	}

	public static function admin_assets( $hook ) {
		if ( 'settings_page_aw-open-graph' === $hook ) {
			wp_enqueue_media();
		}
	}

	public static function conflict_notice() {
		$c = self::conflicting_plugin();
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $c && $screen && 'settings_page_aw-open-graph' === $screen->id ) {
			printf( '<div class="notice notice-warning"><p>%s is active and already adds Open Graph tags, so Adhesivewale Open Graph is paused to avoid duplicate tags.</p></div>', esc_html( $c ) );
		}
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = self::settings();
		$o   = self::OPT;
		$img = $s['default_image'] ? wp_get_attachment_image_url( $s['default_image'], 'medium' ) : '';
		?>
		<div class="wrap">
			<h1>Open Graph (link previews)</h1>
			<p>Controls how adhesivewale.in links look when shared on WhatsApp, Facebook, LinkedIn and X. Products automatically use their own image, price and stock status.</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'aw_og' ); ?>
				<table class="form-table" role="presentation">
					<tr><th>Default share image</th><td>
						<div id="aw-og-preview" style="margin-bottom:8px"><?php if ( $img ) : ?><img src="<?php echo esc_url( $img ); ?>" style="max-width:300px;height:auto;border:1px solid #ddd"><?php endif; ?></div>
						<input type="hidden" id="aw-og-image" name="<?php echo esc_attr( $o ); ?>[default_image]" value="<?php echo (int) $s['default_image']; ?>">
						<button type="button" class="button" id="aw-og-pick">Choose image</button>
						<button type="button" class="button-link" id="aw-og-clear" style="margin-left:8px">Remove</button>
						<p class="description">Used for the homepage and any page without its own image. Best size: <strong>1200 × 630 px</strong>, JPG under 300 KB (WhatsApp skips big images). If empty, the site logo is used.</p>
					</td></tr>
					<tr><th><label for="aw-og-home">Homepage description</label></th><td>
						<textarea id="aw-og-home" rows="3" class="large-text" maxlength="300" name="<?php echo esc_attr( $o ); ?>[home_description]" placeholder="<?php echo esc_attr( get_bloginfo( 'description' ) ); ?>"><?php echo esc_textarea( $s['home_description'] ); ?></textarea>
						<p class="description">1–2 sentences shown under the link, e.g. "Buy Fevicol, Araldite, Pidilite and 500+ industrial adhesives online. Bulk & B2B pricing, delivery across India."</p>
					</td></tr>
					<tr><th>Search engines</th><td>
						<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[meta_description]" value="1" <?php checked( $s['meta_description'] ); ?>> Also add &lt;meta name="description"&gt; (shown by Google under your link)</label>
					</td></tr>
					<tr><th><label for="aw-og-tw">X / Twitter username</label></th><td>
						@<input id="aw-og-tw" type="text" class="regular-text" style="max-width:200px" name="<?php echo esc_attr( $o ); ?>[twitter_site]" value="<?php echo esc_attr( $s['twitter_site'] ); ?>"> <span class="description">Optional</span>
					</td></tr>
					<tr><th><label for="aw-og-fb">Facebook App ID</label></th><td>
						<input id="aw-og-fb" type="text" class="regular-text" style="max-width:200px" name="<?php echo esc_attr( $o ); ?>[fb_app_id]" value="<?php echo esc_attr( $s['fb_app_id'] ); ?>"> <span class="description">Optional — only for Facebook Insights.</span>
					</td></tr>
					<tr><th><label for="aw-og-loc">Language</label></th><td>
						<select id="aw-og-loc" name="<?php echo esc_attr( $o ); ?>[locale]">
							<?php foreach ( array( 'en_IN' => 'English (India)', 'hi_IN' => 'Hindi', 'en_US' => 'English (US)', 'en_GB' => 'English (UK)' ) as $k => $v ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['locale'], $k ); ?>><?php echo esc_html( $v ); ?></option>
							<?php endforeach; ?>
						</select>
					</td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<h2>Check your links</h2>
			<p>After saving, paste any page address into these free checkers (they also refresh old cached previews):</p>
			<ul style="list-style:disc;margin-left:20px">
				<li><a href="https://developers.facebook.com/tools/debug/" target="_blank" rel="noopener">Facebook Sharing Debugger</a> (also used by WhatsApp) — press "Scrape Again"</li>
				<li><a href="https://www.linkedin.com/post-inspector/" target="_blank" rel="noopener">LinkedIn Post Inspector</a></li>
				<li><a href="https://www.opengraph.xyz/" target="_blank" rel="noopener">opengraph.xyz</a> — preview for all networks</li>
			</ul>
		</div>
		<script>
		(function ($) {
			var frame;
			$('#aw-og-pick').on('click', function (e) {
				e.preventDefault();
				if (frame) { frame.open(); return; }
				frame = wp.media({ title: 'Default share image (1200 × 630)', library: { type: 'image' }, multiple: false });
				frame.on('select', function () {
					var a = frame.state().get('selection').first().toJSON();
					$('#aw-og-image').val(a.id);
					var u = (a.sizes && a.sizes.medium) ? a.sizes.medium.url : a.url;
					$('#aw-og-preview').empty().append($('<img>').attr('src', u).css({ maxWidth: '300px', height: 'auto', border: '1px solid #ddd' }));
				});
				frame.open();
			});
			$('#aw-og-clear').on('click', function () { $('#aw-og-image').val(0); $('#aw-og-preview').empty(); });
		})(jQuery);
		</script>
		<?php
	}
}

AW_Open_Graph::init();
