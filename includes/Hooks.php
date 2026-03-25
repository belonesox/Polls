<?php

namespace MediaWiki\Extension\Polls;

use DatabaseUpdater;
use Parser;

class Hooks {
    public static bool $adminMode = false;

    public static function onParserFirstCallInit( Parser $parser ): bool {
        $parser->setHook( 'poll', [ self::class, 'renderPollTag' ] );
        return true;
    }

    public static function renderPollTag( string $input, array $args, Parser $parser ): string {
        return self::$adminMode
            ? SpecialPolls::adminPoll( $input, $args, $parser )
            : WikiPoll::renderPoll( $input, $args, $parser );
    }

    public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ): void {
        $dbType = $updater->getDB()->getType();
        $base = dirname( __DIR__ ) . '/sql';

        $map = [
            'mysql' => "$base/mysql/tables.sql",
            'sqlite' => "$base/sqlite/tables.sql",
            'postgres' => "$base/postgres/tables.sql",
        ];

        if ( isset( $map[$dbType] ) ) {
            $updater->addExtensionTable( 'poll_vote', $map[$dbType] );
        }
    }
}
