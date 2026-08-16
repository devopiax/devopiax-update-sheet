/**
 * Devopiax Update Sheet — admin behaviour.
 *
 * Two jobs: fire the manual sync over AJAX without leaving the page, and keep
 * the log viewer pinned to its newest line.
 */
( function ( $ ) {
	'use strict';

	var config = window.devopiaxSync || {};
	var i18n = config.i18n || {};

	/**
	 * Scroll a textarea to its last line.
	 *
	 * @param {jQuery} $el Textarea element.
	 */
	function scrollToBottom( $el ) {
		if ( ! $el.length ) {
			return;
		}

		$el.each( function () {
			this.scrollTop = this.scrollHeight;
		} );
	}

	/**
	 * Escape a string for safe insertion into markup.
	 *
	 * @param {string} value Raw string.
	 * @return {string} Escaped string.
	 */
	function esc( value ) {
		return $( '<div/>' ).text( value == null ? '' : String( value ) ).html();
	}

	/**
	 * Render the outcome of a manual run.
	 *
	 * @param {jQuery}  $target Container.
	 * @param {boolean} ok      Whether the run succeeded.
	 * @param {string}  message Human readable summary.
	 * @param {Object}  stats   Optional statistics object.
	 */
	function renderResult( $target, ok, message, stats ) {
		var html = '<div class="notice notice-' + ( ok ? 'success' : 'error' ) + ' inline"><p>' + esc( message ) + '</p></div>';

		if ( ok && stats ) {
			html += '<table class="devopiax-run-result__table"><tbody>' +
				'<tr><th>Rows</th><td>' + esc( stats.rows ) + '</td></tr>' +
				'<tr><th>Updated</th><td>' + esc( stats.updated ) + '</td></tr>' +
				'<tr><th>Skipped</th><td>' + esc( stats.skipped ) + '</td></tr>' +
				'<tr><th>Failed</th><td>' + esc( stats.failed ) + '</td></tr>' +
				'<tr><th>Duration</th><td>' + esc( stats.duration ) + 's</td></tr>' +
				'</tbody></table>';
		}

		$target.html( html );
	}

	$( function () {
		var $runButton = $( '#devopiax-run-sync' );
		var $result = $( '#devopiax-run-result' );
		var $logViewer = $( '#devopiax-log-viewer' );
		var $refreshLog = $( '#devopiax-refresh-log' );

		// Pin the log to the newest entry on load.
		scrollToBottom( $logViewer );

		// --- Manual run -------------------------------------------------
		$runButton.on( 'click', function ( event ) {
			event.preventDefault();

			if ( ! window.confirm( i18n.confirmRun || 'Start a synchronisation now?' ) ) {
				return;
			}

			var originalLabel = $runButton.text();
			var dryRun = $( '#devopiax-dry-run' ).is( ':checked' ) ? '1' : '0';

			$runButton.prop( 'disabled', true ).text( i18n.running || 'Synchronising…' );
			$result.html( '<p><span class="devopiax-spinner"></span>' + esc( i18n.running || 'Synchronising…' ) + '</p>' );

			$.post( config.ajaxUrl, {
				action: 'devopiax_sync_run',
				nonce: config.nonce,
				dry_run: dryRun
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						renderResult( $result, true, response.data.message, response.data.stats );
					} else {
						var message = response && response.data && response.data.message
							? response.data.message
							: ( i18n.genericErr || 'The request failed.' );
						renderResult( $result, false, message );
					}
				} )
				.fail( function ( xhr ) {
					// A timeout here usually means the sync is still running server-side.
					var message = ( i18n.genericErr || 'The request failed.' );

					if ( xhr && 0 === xhr.status ) {
						message += ' (connection interrupted — the run may still be in progress)';
					}

					renderResult( $result, false, message );
				} )
				.always( function () {
					$runButton.prop( 'disabled', false ).text( originalLabel );
				} );
		} );

		// --- Log refresh ------------------------------------------------
		$refreshLog.on( 'click', function ( event ) {
			event.preventDefault();

			var originalLabel = $refreshLog.text();
			$refreshLog.prop( 'disabled', true );

			$.post( config.ajaxUrl, {
				action: 'devopiax_sync_log',
				nonce: config.nonce
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						$logViewer.val( response.data.log );
						scrollToBottom( $logViewer );
					}
				} )
				.always( function () {
					$refreshLog.prop( 'disabled', false ).text( originalLabel );
				} );
		} );
	} );
}( jQuery ) );
