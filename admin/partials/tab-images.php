<?php
/**
 * Image optimization tab (admin.php?page=ratesight&tab=images).
 *
 * One form saves the whole ratesight_options_images group, so every option of the group is a
 * field here (an option a form does not carry is written as empty on save).
 *
 * @package    Ratesight
 * @subpackage Ratesight/admin/partials
 */

defined( 'ABSPATH' ) || die;

settings_errors();
$rs_img     = Ratesight_Options::get_all();
$rs_env     = Ratesight_Image_Optimizer::environment();
$rs_set     = Ratesight_Image_Optimizer::settings();
$rs_has_geo = $rs_set['location'] !== null;
// The location the Ratesight dashboard supplied from the Google listing (null when there is none).
$rs_listing     = Ratesight_Photo_Location::stored();
$rs_use_listing = Ratesight_Photo_Location::use_suggested();
$rs_listing_on  = $rs_listing !== null && $rs_use_listing;
$rs_partial     = Ratesight_Photo_Location::site_location() === null && ( trim( (string) $rs_img['img_geo_lat'] ) !== '' || trim( (string) $rs_img['img_geo_lng'] ) !== '' );
$rs_coord       = static function ( float $value ): string {
	return rtrim( rtrim( sprintf( '%.7F', $value ), '0' ), '.' );
};
$rs_listing_text = $rs_listing === null ? '' : implode( ', ', array_filter( array( $rs_coord( $rs_listing['lat'] ), $rs_coord( $rs_listing['lng'] ), $rs_listing['city'], $rs_listing['state'] ), static function ( $part ) { return $part !== ''; } ) );
// Other image optimizers active on this site, and whether the dashboard switched this one on.
$rs_others   = Ratesight_Image_Optimizer::other_optimizers();
$rs_switch   = Ratesight_Image_Optimizer::switch_record();
$rs_switched = $rs_set['enabled'] && $rs_switch['by'] === 'dashboard' ? strtotime( (string) $rs_switch['at'] ) : false;
// The run over existing photos that the dashboard starts: one line, shown once there is one.
$rs_run     = Ratesight_Image_Existing_Run::admin_line();
$rs_yes_no  = static function ( bool $ok ): string {
	return $ok ? '<strong style="color:#137333;">Yes</strong>' : '<strong style="color:#b32d2e;">No</strong>';
};
?>
<form method="post" action="options.php">
<?php settings_fields( 'ratesight_options_images' ); ?>
<?php // What the two boxes the dashboard can also change showed: an untouched box never undoes a newer change. ?>
<input type="hidden" name="<?php echo esc_attr( Ratesight_Image_Optimizer::shown_field( 'img_opt_enabled' ) ); ?>" value="<?php echo $rs_img['img_opt_enabled'] ? '1' : '0'; ?>">
<input type="hidden" name="<?php echo esc_attr( Ratesight_Image_Optimizer::shown_field( 'img_opt_keep_original' ) ); ?>" value="<?php echo $rs_img['img_opt_keep_original'] ? '1' : '0'; ?>">

<h2 class="rs-section">Image optimization</h2>
<div class="rs-card">
<div class="rs-card-body">
<table class="form-table" role="presentation">
	<tr>
		<th scope="row">Optimize uploads</th>
		<td>
			<label>
				<input type="checkbox" name="ratesight_img_opt_enabled" value="1" <?php checked( (int) $rs_img['img_opt_enabled'], 1 ); ?>>
				Resize, compress and clean the metadata of new image uploads
			</label>
			<p class="description">Off by default. While off, uploads are stored exactly as WordPress stores them.</p>
<?php if ( $rs_switched ) : ?>
			<p>Switched on from your Ratesight dashboard on <?php echo esc_html( (string) wp_date( 'F j, Y', $rs_switched ) ); ?>. Untick to switch it off.</p>
<?php endif; ?>
<?php if ( $rs_others !== array() ) : ?>
			<p style="color:#b32d2e;"><strong>Another image optimizer is active on this site: <?php echo esc_html( implode( ', ', $rs_others ) ); ?>.</strong> Use only one, so that images are not processed twice.</p>
<?php endif; ?>
		</td>
	</tr>
	<tr>
		<th scope="row"><label for="ratesight_img_opt_max_edge">Maximum long edge</label></th>
		<td>
			<input type="number" min="0" max="12000" step="1" id="ratesight_img_opt_max_edge" name="ratesight_img_opt_max_edge" value="<?php echo esc_attr( (string) $rs_img['img_opt_max_edge'] ); ?>" class="small-text"> px
			<p class="description">Larger images are scaled down to this width or height (never enlarged). 0 = do not resize. Allowed: 320 to 12000.</p>
		</td>
	</tr>
	<tr>
		<th scope="row"><label for="ratesight_img_opt_format">Format for new uploads</label></th>
		<td>
			<select id="ratesight_img_opt_format" name="ratesight_img_opt_format">
				<option value="webp" <?php selected( $rs_img['img_opt_format'], 'webp' ); ?>>WebP</option>
				<option value="avif" <?php selected( $rs_img['img_opt_format'], 'avif' ); ?>>AVIF when supported, otherwise WebP</option>
				<option value="original" <?php selected( $rs_img['img_opt_format'], 'original' ); ?>>Keep the uploaded format</option>
			</select>
			<p class="description">When the server cannot write the chosen format, the upload keeps its own format. A conversion that would make the file larger is not kept. Animated GIF, WebP and PNG files are never re-encoded. AVIF encoding is slow: sizes that do not fit in the upload's time limit are written in the uploaded format (WebP for TIFF and BMP) until "Optimize existing images" below finishes them.</p>
		</td>
	</tr>
	<tr>
		<th scope="row"><label for="ratesight_img_opt_quality">Quality</label></th>
		<td>
			<input type="number" min="40" max="100" step="1" id="ratesight_img_opt_quality" name="ratesight_img_opt_quality" value="<?php echo esc_attr( (string) $rs_img['img_opt_quality'] ); ?>" class="small-text">
			<p class="description">WebP, AVIF and JPEG quality for the image and every size WordPress generates (default 82).</p>
		</td>
	</tr>
	<tr>
		<th scope="row">Keep originals</th>
		<td>
			<label>
				<input type="checkbox" name="ratesight_img_opt_keep_original" value="1" <?php checked( (int) $rs_img['img_opt_keep_original'], 1 ); ?>>
				Keep a backup copy of each original (metadata removed) in <code>uploads/<?php echo esc_html( Ratesight_Image_Optimizer::BACKUP_DIR ); ?></code>
			</label>
			<p class="description">Off by default: originals are not kept, and nothing stays in the public uploads folder. Backups use extra disk space and are what makes rollback of the bulk tool possible.</p>
		</td>
	</tr>
	<tr>
		<th scope="row">WebP copies of PNG photos</th>
		<td>
			<label>
				<input type="checkbox" name="ratesight_img_webp_copies" value="1" <?php checked( (int) $rs_img['img_webp_copies'], 1 ); ?>>
				Show a smaller WebP copy of existing PNG photos on public pages
			</label>
			<p class="description">Off by default, and separate from the format for new uploads. The PNG files, their addresses and your saved content do not change. Make the copies with "Make WebP copies" below. When you switch this off, pages show the PNG files again and the copies stay on disk. They also stay when the plugin is deleted.</p>
		</td>
	</tr>
</table>
</div>
</div>

<h2 class="rs-section">Business location in photos</h2>
<div class="rs-card">
<div class="rs-card-body">
<p class="description" style="margin-top:12px;">While optimization is on, location data from phones, camera details and serial numbers, owner names, copyright notices, keywords and titles stored in the file are removed from newly uploaded JPEG, PNG and WebP images and every size WordPress makes of them (HEIC photos included once WordPress has converted them to JPEG). The Media Library title and caption WordPress may already have copied from the file are not changed. Images uploaded earlier are cleaned by "Optimize existing images" below. When both coordinates are set, the business location below is written into each image instead. It is never taken from a visitor or from the photo. <?php echo $rs_listing_on ? 'While the coordinates below are empty, the location from your Google listing is written.' : 'With no coordinates, images are only cleaned.'; ?></p>
<p class="description">Not every file can be cleaned: a HEIC, TIFF, GIF or other original that WordPress keeps as uploaded still holds its own metadata, and files over <?php echo esc_html( (string) (int) round( Ratesight_Image_Metadata::MAX_BYTES / 1048576 ) ); ?> MB (or too large for this server's PHP memory) are left exactly as uploaded.</p>
<?php if ( $rs_partial ) : ?>
	<p style="color:#b32d2e;"><strong>Both latitude and longitude are needed.</strong> <?php echo $rs_listing_on ? 'Until both are valid, the location from your Google listing is used.' : 'Until both are valid, images are only cleaned.'; ?></p>
<?php endif; ?>
<table class="form-table" role="presentation">
	<tr>
		<th scope="row"><label for="ratesight_img_geo_lat">Latitude</label></th>
		<td><input type="text" inputmode="decimal" id="ratesight_img_geo_lat" name="ratesight_img_geo_lat" value="<?php echo esc_attr( (string) $rs_img['img_geo_lat'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $rs_listing === null ? 'e.g. 40.4406' : $rs_coord( $rs_listing['lat'] ) ); ?>"></td>
	</tr>
	<tr>
		<th scope="row"><label for="ratesight_img_geo_lng">Longitude</label></th>
		<td><input type="text" inputmode="decimal" id="ratesight_img_geo_lng" name="ratesight_img_geo_lng" value="<?php echo esc_attr( (string) $rs_img['img_geo_lng'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $rs_listing === null ? 'e.g. -79.9959' : $rs_coord( $rs_listing['lng'] ) ); ?>"></td>
	</tr>
	<tr>
		<th scope="row"><label for="ratesight_img_geo_city">City (optional)</label></th>
		<td><input type="text" maxlength="100" id="ratesight_img_geo_city" name="ratesight_img_geo_city" value="<?php echo esc_attr( (string) $rs_img['img_geo_city'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $rs_listing['city'] ?? '' ); ?>"></td>
	</tr>
	<tr>
		<th scope="row"><label for="ratesight_img_geo_state">State (optional)</label></th>
		<td><input type="text" maxlength="100" id="ratesight_img_geo_state" name="ratesight_img_geo_state" value="<?php echo esc_attr( (string) $rs_img['img_geo_state'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $rs_listing['state'] ?? '' ); ?>"></td>
	</tr>
	<tr>
		<th scope="row">Point for each photo</th>
		<td>
			<label>
				<input type="checkbox" name="ratesight_img_geo_vary" value="1" <?php checked( (int) (bool) $rs_img['img_geo_vary'], 1 ); ?>>
				Vary the point slightly for each photo (a few metres, like a phone's GPS)
			</label>
			<p class="description">On by default. Each photo gets its own point 5 to 40 metres from the business location, and keeps it. Unticked, every photo gets exactly the same point.</p>
		</td>
	</tr>
<?php if ( $rs_listing !== null ) : ?>
	<tr>
		<th scope="row">Your Google listing</th>
		<td>
			<p style="margin-top:0;">From your Google listing: <?php echo esc_html( $rs_listing_text ); ?>. <?php echo $rs_use_listing ? 'Used when the fields above are empty.' : 'Not used while the box below is unticked.'; ?></p>
			<label>
				<input type="checkbox" name="ratesight_img_geo_use_suggested" value="1" <?php checked( $rs_use_listing ); ?>>
				Use the location from my Google listing when the fields are empty
			</label>
		</td>
	</tr>
<?php endif; ?>
</table>
<?php if ( $rs_listing === null ) : ?>
	<?php // Nothing from the Google listing yet: no checkbox is shown, and the stored choice is carried so that saving this form keeps it (an option a form does not carry is written as empty). ?>
	<input type="hidden" name="ratesight_img_geo_use_suggested" value="<?php echo esc_attr( $rs_use_listing ? '1' : '0' ); ?>">
<?php endif; ?>
<div class="rs-submit"><?php submit_button( 'Save image settings', 'primary', 'submit', false ); ?></div>
</div>
</div>
</form>

<h2 class="rs-section">This server</h2>
<div class="rs-card">
<div class="rs-card-body">
<table class="form-table" role="presentation">
	<tr><th scope="row">GD / Imagick</th><td><?php echo wp_kses_post( $rs_yes_no( $rs_env['gd'] ) . ' / ' . $rs_yes_no( $rs_env['imagick'] ) ); ?></td></tr>
	<tr><th scope="row">Can write WebP / AVIF</th><td><?php echo wp_kses_post( $rs_yes_no( $rs_env['webp'] ) . ' / ' . $rs_yes_no( $rs_env['avif'] ) ); ?></td></tr>
	<tr><th scope="row">Location written</th><td><?php echo wp_kses_post( $rs_yes_no( $rs_has_geo ) ); ?></td></tr>
</table>
<?php if ( ! $rs_env['gd'] && ! $rs_env['imagick'] ) : ?>
	<p class="description">No image library: images are not resized, compressed or converted. Metadata is still cleaned for JPEG, PNG and WebP.</p>
<?php endif; ?>
</div>
</div>

<h2 class="rs-section">Optimize existing images</h2>
<div class="rs-card">
<div class="rs-card-body">
<?php if ( $rs_run !== null ) : ?>
<p id="rs-img-run" style="margin-top:12px;">
	<strong id="rs-img-run-text" aria-live="polite"><?php echo esc_html( $rs_run['text'] ); ?></strong>
	<button type="button" class="button" id="rs-img-run-button" data-action="<?php echo esc_attr( $rs_run['action'] ); ?>"<?php echo $rs_run['action'] === '' ? ' hidden' : ''; ?>><?php echo $rs_run['action'] === 'allow' ? 'Allow it again' : 'Stop'; ?></button>
</p>
<?php endif; ?>
<p class="description" style="margin-top:12px;">Existing images are optimized in place: same file names, same format, same URLs, so pages that already show them keep working. Each image and all its sizes are resized to the maximum long edge, recompressed when that makes them smaller, and cleaned. Files over <?php echo esc_html( (string) (int) round( Ratesight_Image_Metadata::MAX_BYTES / 1048576 ) ); ?> MB are skipped. With AVIF chosen, sizes of new uploads that did not fit in the upload's time limit are kept in their original format and are encoded as AVIF here (the earlier size file is kept, because a post may link to it). Runs a few images per request while this page is open.</p>
<?php if ( Ratesight_Image_Optimizer::png_tools() ) : ?>
<p class="description"><?php echo $rs_set['keep_original'] ? 'PNG photos are also reduced to 256 colors where that saves at least 10% and looks the same; their originals are kept, so you can roll back.' : 'PNG photos keep all their colors, and so stay large, while "Keep originals" is off.'; ?></p>
<?php endif; ?>
<p>
	<button type="button" class="button" id="rs-img-count">Count images (dry run)</button>
	<button type="button" class="button button-primary" id="rs-img-apply" disabled>Optimize existing images</button>
	<button type="button" class="button" id="rs-img-stop" disabled>Stop</button>
	<button type="button" class="button" id="rs-img-rollback" disabled>Roll back to originals</button>
</p>
<p id="rs-img-summary" aria-live="polite"></p>
<ul id="rs-img-log" style="max-height:220px;overflow:auto;font-size:12px;margin:0;"></ul>
</div>
</div>

<h2 class="rs-section">WebP copies of PNG photos</h2>
<div class="rs-card">
<div class="rs-card-body">
<p class="description" style="margin-top:12px;">Makes a WebP copy beside each PNG photo and its sizes (photo.png gets photo.png.webp) where that saves at least 10% and looks the same. If you also optimize existing images above, do that first: a PNG that changes later is shown itself until you run this again. The first copy is loaded once from its own address to check that this server sends it correctly. Copies use extra disk space. Runs while this page is open.</p>
<p class="description">Images that a theme or page builder prints in its own way, and background images, keep showing the PNG.</p>
<p>
	<button type="button" class="button" id="rs-webp-count">Count PNG photos</button>
	<button type="button" class="button button-primary" id="rs-webp-apply" disabled>Make WebP copies</button>
	<button type="button" class="button" id="rs-webp-stop" disabled>Stop</button>
</p>
<p id="rs-webp-summary" aria-live="polite"></p>
<ul id="rs-webp-log" style="max-height:220px;overflow:auto;font-size:12px;margin:0;"></ul>
</div>
</div>

<script>
( function ( $ ) {
	var nonce = <?php echo wp_json_encode( wp_create_nonce( Ratesight_Image_Optimizer::NONCE ) ); ?>;
	var running = false;
	var $sum = $( '#rs-img-summary' ), $log = $( '#rs-img-log' );

	function text( s ) { return $( '<div>' ).text( s ).html(); }
	function line( s ) { $log.prepend( '<li>' + text( s ) + '</li>' ); }
	function kb( n ) { return Math.round( ( n || 0 ) / 1024 ) + ' KB'; }
	function setRunning( on ) {
		running = on;
		$( '#rs-img-stop' ).prop( 'disabled', ! on );
		$( '#rs-img-count' ).prop( 'disabled', on );
		if ( on ) { $( '#rs-img-apply, #rs-img-rollback' ).prop( 'disabled', true ); }
	}
	function post( action, extra ) {
		return $.post( ajaxurl, $.extend( { action: action, nonce: nonce }, extra || {} ) );
	}
	function count() {
		post( 'ratesight_img_opt_status' ).done( function ( r ) {
			if ( ! r || ! r.success ) { $sum.text( ( r && r.data && r.data.message ) || 'Request failed.' ); return; }
			var d = r.data;
			$sum.text( 'Dry run: ' + d.candidates + ' image(s) to optimize' + ( d.png_again ? ' (' + d.png_again + ' of them PNG photos optimized before that may get smaller)' : '' ) + ', ' + d.optimized + ' already optimized, ' + d.failed + ' skipped after an error, ' + d.rollbackable + ' with backups' + ( d.avif_pending ? ', ' + d.avif_pending + ' with sizes still to encode as AVIF' : '' ) + '. Nothing was written.' + ( d.enabled ? '' : ' Turn on Image optimization and save before optimizing.' ) );
			$( '#rs-img-apply' ).prop( 'disabled', ! d.enabled || ( d.candidates + ( d.avif_pending || 0 ) ) < 1 );
			$( '#rs-img-rollback' ).prop( 'disabled', d.rollbackable < 1 );
		} ).fail( function () { $sum.text( 'Request failed.' ); } );
	}
	function loop( action, confirmWord ) {
		if ( ! running ) { count(); return; }
		post( action, { confirm: confirmWord } ).done( function ( r ) {
			if ( ! r || ! r.success ) {
				line( ( r && r.data && r.data.message ) || 'Request failed.' );
				if ( r && r.data && r.data.busy ) { setTimeout( function () { loop( action, confirmWord ); }, 5000 ); return; }
				setRunning( false ); count(); return;
			}
			$.each( r.data.items || [], function ( i, it ) {
				line( '#' + it.id + ' ' + it.status + ( it.bytes_before ? ' (' + kb( it.bytes_before ) + ' to ' + kb( it.bytes_after ) + ')' : '' ) + ( it.message ? ': ' + it.message : '' ) );
			} );
			$sum.text( r.data.remaining + ' remaining.' );
			if ( r.data.done ) { setRunning( false ); count(); return; }
			loop( action, confirmWord );
		} ).fail( function () { line( 'Request failed; stopped.' ); setRunning( false ); count(); } );
	}

	// The run over existing photos: Stop here is the owner's stop; Allow lets it be started again.
	$( '#rs-img-run-button' ).on( 'click', function () {
		var $button = $( this ), action = $button.attr( 'data-action' );
		if ( action !== 'stop' && action !== 'allow' ) { return; }
		$button.prop( 'disabled', true );
		post( 'ratesight_img_existing_' + action ).done( function ( r ) {
			var d = r && r.success ? r.data : null;
			if ( ! d ) { $( '#rs-img-run-text' ).text( 'Request failed.' ); $button.prop( 'disabled', false ); return; }
			$( '#rs-img-run-text' ).text( d.text );
			$button.attr( 'data-action', d.action ).text( d.action === 'allow' ? 'Allow it again' : 'Stop' ).prop( 'hidden', d.action === '' ).prop( 'disabled', false );
		} ).fail( function () { $( '#rs-img-run-text' ).text( 'Request failed.' ); $button.prop( 'disabled', false ); } );
	} );

	// WebP copies: a pass over the PNG photos, each request goes on where the one before ended.
	var webpOn = false;
	function webpLine( s ) { $( '#rs-webp-log' ).prepend( '<li>' + text( s ) + '</li>' ); }
	function webpEnd( s ) {
		webpOn = false;
		$( '#rs-webp-stop' ).prop( 'disabled', true );
		$( '#rs-webp-count' ).prop( 'disabled', false );
		if ( s ) { webpLine( s ); }
		webpCount();
	}
	function webpCount() {
		post( 'ratesight_img_webp_status' ).done( function ( r ) {
			if ( ! r || ! r.success ) { $( '#rs-webp-summary' ).text( ( r && r.data && r.data.message ) || 'Request failed.' ); return; }
			var d = r.data;
			$( '#rs-webp-summary' ).text( ( d.complete ? '' : 'Counted so far: ' ) + d.images + ' PNG image(s), ' + d.todo + ' with files still to do. ' + d.copies + ' file(s) have a copy (' + kb( d.png_bytes ) + ' as PNG, ' + kb( d.copy_bytes ) + ' as WebP), ' + d.without + ' keep the PNG only.' + ( d.proof ? ' ' + d.proof : '' ) + ( d.refusal ? ' ' + d.refusal : '' ) );
			$( '#rs-webp-apply' ).prop( 'disabled', webpOn || !! d.refusal || ( d.complete && d.todo < 1 && ! d.proof ) );
		} ).fail( function () { $( '#rs-webp-summary' ).text( 'Request failed.' ); } );
	}
	function webpLoop( after ) {
		if ( ! webpOn ) { webpEnd(); return; }
		post( 'ratesight_img_webp_apply', { after: after } ).done( function ( r ) {
			if ( ! r || ! r.success ) {
				if ( r && r.data && r.data.busy ) { webpLine( r.data.message ); setTimeout( function () { webpLoop( after ); }, 5000 ); return; }
				webpEnd( ( r && r.data && r.data.message ) || 'Request failed.' ); return;
			}
			$.each( r.data.items || [], function ( i, it ) {
				webpLine( '#' + it.id + ' ' + it.status + ( it.bytes_before ? ' (' + kb( it.bytes_before ) + ' to ' + kb( it.bytes_after ) + ')' : '' ) + ( it.message ? ': ' + it.message : '' ) );
			} );
			if ( r.data.done ) { webpEnd( r.data.message || 'Done.' ); return; }
			webpLoop( r.data.after );
		} ).fail( function ( x ) {
			var d = x && x.responseJSON && x.responseJSON.data;
			if ( d && d.busy ) { webpLine( d.message ); setTimeout( function () { webpLoop( after ); }, 5000 ); return; }
			webpEnd( ( d && d.message ) || 'Request failed; stopped. You can start it again.' );
		} );
	}
	$( '#rs-webp-count' ).on( 'click', webpCount );
	$( '#rs-webp-stop' ).on( 'click', function () { webpOn = false; $( this ).prop( 'disabled', true ); } );
	$( '#rs-webp-apply' ).on( 'click', function () {
		webpOn = true;
		$( '#rs-webp-apply, #rs-webp-count' ).prop( 'disabled', true );
		$( '#rs-webp-stop' ).prop( 'disabled', false );
		webpLoop( 0 );
	} );

	$( '#rs-img-count' ).on( 'click', count );
	$( '#rs-img-stop' ).on( 'click', function () { running = false; $( this ).prop( 'disabled', true ); } );
	$( '#rs-img-apply' ).on( 'click', function () {
		if ( ! window.confirm( 'Optimize existing images in place now? Without "Keep originals" this cannot be undone.' ) ) { return; }
		setRunning( true ); loop( 'ratesight_img_opt_apply', 'apply' );
	} );
	$( '#rs-img-rollback' ).on( 'click', function () {
		if ( ! window.confirm( 'Restore the backed-up originals of every image the bulk tool optimized?' ) ) { return; }
		setRunning( true ); loop( 'ratesight_img_opt_rollback', 'rollback' );
	} );
} )( jQuery );
</script>
