<?php
/**
 * Server side of scripts/LibertyInlineSave.js: tells a script-driven post from a plain one and answers it in JSON.
 *
 * A page that saves one value keeps its normal post-and-redirect for a browser without script, and for a script post
 * ($wants() is true) answers with reply() instead of redirecting.
 *
 * @package liberty
 */
namespace Bitweaver\Liberty;

class LibertyInlineSave {

	/** True when the request came from LibertyInlineSave.js (fetch sets the header). */
	public static function wants(): bool {
		return strtolower( (string)( $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '' ) ) === 'xmlhttprequest';
	}

	/**
	 * Answer a script post and stop.
	 *
	 * @param bool        $pOk       the save worked
	 * @param string|null $pValue    the value as stored, shown back in the box
	 * @param bool        $pRemoved  the row no longer belongs on the page (a value of 0 on a list of what is in stock)
	 * @param string      $pMessage  what to tell the person when it did not work
	 * @param array       $pExtra    more keys for the answer (the dialog sends page => true to say this one needs its whole page)
	 */
	public static function reply( bool $pOk, ?string $pValue = null, bool $pRemoved = false, string $pMessage = '', array $pExtra = [] ): never {
		header( 'Content-Type: application/json; charset=utf-8' );
		$body = [ 'ok' => $pOk ] + $pExtra;
		if( $pValue !== null ) {
			$body['value'] = $pValue;
		}
		if( $pRemoved ) {
			$body['removed'] = true;
		}
		if( $pMessage !== '' ) {
			$body['message'] = $pMessage;
		}
		echo json_encode( $body );
		die;
	}
}
