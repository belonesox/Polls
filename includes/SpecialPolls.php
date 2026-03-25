<?php

namespace MediaWiki\Extension\Polls;

use ContentHandler;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

class SpecialPolls extends SpecialPage {
    private static ?string $currentId = null;
    private static ?WikiPoll $currentPoll = null;

    public function __construct() {
        parent::__construct( 'Polls', 'viewpolls' );
    }

    public function execute( $subPage ): void {
        $this->setHeaders();
        $this->checkPermissions();

        $output = $this->getOutput();
        $output->addModuleStyles( [ 'ext.polls.styles' ] );

        [ $pageTitle, $pollId ] = $this->resolveRequest( (string)$subPage );

        if ( !$pollId || preg_match( '/\W/', $pollId ) || !$pageTitle || !$pageTitle->exists() ) {
            $output->setPageTitle( $this->msg( 'wikipoll-no-id-title' ) );
            $output->addHTML(
                $this->renderLookupForm(
                    $this->msg( 'wikipoll-no-id-text' )->parse(),
                    $this->getPageTitle()->getLocalURL(),
                    $pageTitle ? $pageTitle->getPrefixedText() : '',
                    $pollId ?? ''
                )
            );
            return;
        }

        if ( $subPage === null || $subPage === '' ) {
            $target = $this->getPageTitle( $pageTitle->getPrefixedText() . '/' . $pollId );
            $output->redirect( $target->getFullURL() );
            return;
        }

        $services = MediaWikiServices::getInstance();
        $wikiPage = $services->getWikiPageFactory()->newFromTitle( $pageTitle );
        $content = $wikiPage->getContent();

        if ( !$content ) {
            $output->setPageTitle( $this->msg( 'wikipoll-not-found-title' ) );
            $output->addHTML(
                $this->renderLookupForm(
                    $this->msg( 'wikipoll-not-found-text' )->parse(),
                    $this->getPageTitle()->getLocalURL(),
                    $pageTitle->getPrefixedText(),
                    $pollId
                )
            );
            return;
        }

        self::$currentId = $pollId;
        self::$currentPoll = null;
        Hooks::$adminMode = true;

        try {
            $parser = $services->getParserFactory()->create();
            $options = ParserOptions::newFromUser( $this->getUser() );
            $parser->parse(
                ContentHandler::getContentText( $content ),
                $pageTitle,
                $options
            );
        } finally {
            Hooks::$adminMode = false;
        }

        if ( !self::$currentPoll ) {
            $output->setPageTitle( $this->msg( 'wikipoll-not-found-title' ) );
            $output->addHTML(
                $this->renderLookupForm(
                    $this->msg( 'wikipoll-not-found-text' )->parse(),
                    $this->getPageTitle()->getLocalURL(),
                    $pageTitle->getPrefixedText(),
                    $pollId
                )
            );
            return;
        }

        $poll = self::$currentPoll;
        $output->setPageTitle( $this->msg( 'wikipoll-admin-title', $pageTitle->getPrefixedText(), $poll->getId() ) );
        $output->addHTML( $poll->htmlAdmin() );
    }

    public static function adminPoll( string $input, array $attr, $parser ): string {
        $poll = WikiPoll::newFromText( $parser, $input );
        if ( $poll instanceof WikiPoll && ( self::$currentPoll === null || $poll->getId() === self::$currentId ) ) {
            self::$currentPoll = $poll;
        }
        return '';
    }

    /**
     * @return array{0:?Title,1:?string}
     */
    private function resolveRequest( string $subPage ): array {
        $request = $this->getRequest();

        if ( $subPage !== '' ) {
            $pos = strrpos( $subPage, '/' );
            if ( $pos === false ) {
                return [ Title::newFromText( $subPage ), null ];
            }

            return [
                Title::newFromText( substr( $subPage, 0, $pos ) ),
                substr( $subPage, $pos + 1 ) ?: null,
            ];
        }

        $page = $request->getText( 'pollpage' );
        $id = $request->getText( 'id' );

        return [
            $page !== '' ? Title::newFromText( $page ) : null,
            $id !== '' ? $id : null,
        ];
    }

    private function renderLookupForm( string $introHtml, string $action, string $page, string $id ): string {
        $pageFieldId = 'mw-polls-pollpage';
        $idFieldId = 'mw-polls-id';

        $rows = [];
        $rows[] = Html::rawElement( 'p', [], $introHtml );

        $formInner =
            Html::rawElement(
                'div',
                [ 'class' => 'mw-polls-form-row' ],
                Html::label( (string)$this->msg( 'wikipoll-form-page' )->text(), $pageFieldId ) .
                Html::input( 'pollpage', $page, 'text', [ 'id' => $pageFieldId ] )
            ) .
            Html::rawElement(
                'div',
                [ 'class' => 'mw-polls-form-row' ],
                Html::label( (string)$this->msg( 'wikipoll-form-id' )->text(), $idFieldId ) .
                Html::input( 'id', $id, 'text', [ 'id' => $idFieldId ] ) .
                Html::rawElement( 'span', [ 'class' => 'mw-polls-form-note' ], (string)$this->msg( 'wikipoll-form-id-optional' )->text() )
            ) .
            Html::rawElement(
                'div',
                [ 'class' => 'mw-polls-form-row' ],
                Html::submitButton( (string)$this->msg( 'wikipoll-form-submit' )->text() )
            );

        $rows[] = Html::rawElement(
            'form',
            [
                'action' => $action,
                'method' => 'post',
                'class' => 'mw-polls-lookup-form',
            ],
            $formInner
        );

        return Html::rawElement( 'div', [ 'class' => 'mw-polls-lookup' ], implode( '', $rows ) );
    }
}
