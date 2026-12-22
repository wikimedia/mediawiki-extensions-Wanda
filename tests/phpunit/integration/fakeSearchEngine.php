<?php

// Router for PHP's built-in server. The index name in the URL selects the behaviour.
$method = $_SERVER['REQUEST_METHOD'];
$path = explode( '/', trim( $_SERVER['REQUEST_URI'], '/' ) );
$index = $path[0];

if ( $index === 'secured' ) {
	$expected = 'Basic ' . base64_encode( 'wanda:s3cret:pass' );
	if ( ( $_SERVER['HTTP_AUTHORIZATION'] ?? '' ) !== $expected ) {
		http_response_code( 401 );
	} else {
		http_response_code( $method === 'HEAD' ? 200 : 404 );
	}
} elseif ( $method === 'HEAD' ) {
	$statuses = [ 'existing' => 200, 'forbidden' => 403 ];
	http_response_code( $statuses[$index] ?? 404 );
} elseif ( $method === 'PUT' ) {
	$statuses = [ 'missing' => 200, 'raced' => 400, 'rejected' => 400 ];
	$status = $statuses[$index] ?? 500;
	if ( $index === 'missing' ) {
		// Only OpenSearch's vector field type is accepted
		$body = file_get_contents( 'php://input' );
		if ( strpos( $body, '"knn_vector"' ) === false || strpos( $body, 'dense_vector' ) !== false ) {
			$status = 400;
		}
	}
	http_response_code( $status );
	if ( $index === 'raced' ) {
		echo '{"error":{"type":"resource_already_exists_exception"}}';
	}
} else {
	http_response_code( 404 );
}
