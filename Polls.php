<?php

if ( function_exists( 'wfLoadExtension' ) ) {
    wfLoadExtension( 'Polls' );
    return;
}

die( 'This version of the Polls extension requires MediaWiki 1.44+.' );
