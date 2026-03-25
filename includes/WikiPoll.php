<?php

namespace MediaWiki\Extension\Polls;

use MailAddress;
use OutputPage;
use HtmlArmor;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Html\Html;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\IDatabase;
use MediaWiki\Context\RequestContext;
use MediaWiki\User\UserMailer;

class WikiPoll {
    private const ARTICLE_MAGIC_WORD = 'ARTICLE4POLL';

    public const POLL_UNAUTH = 0;
    public const POLL_AUTH_VOTE = 1;
    public const POLL_AUTH_DISPLAY = 2;

    private bool $revote = false;
    private bool $openResults = false;
    private bool $openVoters = false;
    private ?string $id = null;
    private bool $uniqueId = false;
    private bool $unsafe = false;
    private bool $isChecks = true;
    private int $points = 0;
    private ?string $end = null;
    private int $authorized = self::POLL_UNAUTH;
    private bool $hideResults = false;
    private bool $restrictIp = false;
    private int|false $emailVotes = false;

    private string $username = '';
    private string $userIp = '';
    private ?array $userVotes = null;
    private bool $tooManyVotes = false;
    private ?array $result = null;
    private array $voters = [];
    private int $total = 0;

    private string $question = '';
    private array $answers = [];

    private Parser $parser;
    private ?ParserOptions $inlineParserOptions = null;

    public static function renderPoll( string $input, array $attr, Parser $parser ): string {
        $parser->getOutput()->addModuleStyles( [ 'ext.polls.styles' ] );
        $parser->getOutput()->updateCacheExpiry( 0 );

        $poll = self::newFromText( $parser, $input );
        if ( !( $poll instanceof self ) ) {
            return $poll;
        }

        $poll->handlePostData( $parser->getTitle() );
        return $poll->render();
    }

    public static function newFromText( Parser $parser, string $text ): self|string {
        $context = RequestContext::getMain();
        $user = $context->getUser();
        $title = $parser->getTitle() ?: $context->getTitle();

        $self = new self();
        $self->parser = $parser;
        $self->userIp = (string)$context->getRequest()->getIP();
        $self->username = $user->isRegistered() ? $user->getName() : $self->userIp;

        $textToHash = $text;
        if ( $title ) {
            $textToHash = str_replace( self::ARTICLE_MAGIC_WORD, (string)$title->getArticleID(), $text );
            $text = str_replace( self::ARTICLE_MAGIC_WORD, $title->getPrefixedText(), $text );
        }

        $self->id = strtoupper( md5( $textToHash ) );

        $lines = preg_split( '/\R/', trim( $text ) ) ?: [];
        while ( $lines !== [] ) {
            $line = strtoupper( trim( $lines[0] ) );
            if ( $line === 'AUTHORIZED' ) {
                $self->authorized = self::POLL_AUTH_VOTE;
            } elseif ( $line === 'CHECKS' ) {
                $self->isChecks = true;
            } elseif ( $line === 'AUTHORIZED_DISPLAY' ) {
                $self->authorized = self::POLL_AUTH_DISPLAY;
            } elseif ( $line === 'ALTERNATIVE' ) {
                $self->points = 1;
                $self->isChecks = false;
            } elseif ( preg_match( '/^POINTS\s*(\d+)$/', $line, $m ) ) {
                $self->points = (int)$m[1];
                $self->isChecks = false;
            } elseif ( preg_match( '/^(END[-_ ]?POLL|POLL[-_ ]?END)\s*(\d{4}-\d{2}-\d{2})$/', $line, $m ) ) {
                $self->end = $m[2];
            } elseif ( $line === 'HIDE_RESULTS' ) {
                $self->hideResults = true;
            } elseif ( $line === 'RESTRICT_IP' ) {
                $self->restrictIp = true;
            } elseif ( preg_match( '/^VOTES(?:_TO_|2)EMAIL\D+(\d+)/', $line, $m ) ) {
                $self->emailVotes = (int)$m[1];
            } elseif ( preg_match( '/^UNSAFE[\s_]*ID=(\S+)$/', $line, $m ) ) {
                $unsafeName = preg_match( '/\W/', $m[1] ) || strlen( $m[1] ) > 31;
                $self->unsafe = true;
                $self->id = 'X' . ( $unsafeName ? substr( md5( $m[1] ), 1 ) : $m[1] );
            } elseif ( $line === 'PAGENAME_ID' || $line === 'UNIQUE' ) {
                $self->uniqueId = true;
            } elseif ( $line === 'REVOTE' || $line === 'ALLOW_RECALL' || $line === 'ALLOW_REVOTE' ) {
                $self->revote = true;
            } elseif ( $line === 'OPEN_RESULTS' ) {
                $self->openResults = true;
            } elseif ( $line === 'OPEN' || $line === 'OPEN_VOTERS' ) {
                $self->openVoters = true;
            } elseif ( $line !== '' ) {
                break;
            }
            array_shift( $lines );
        }

        if ( $self->uniqueId && $title ) {
            $self->id = 'Y' . substr( md5( $self->id . '-' . $title->getPrefixedText() ), 1 );
        }

        if ( $self->points < 1 ) {
            $self->points = 1;
        }

        $questionLine = trim( (string)array_shift( $lines ) );
        $self->question = $self->parseInline( $questionLine );
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( $line !== '' ) {
                $self->answers[] = $self->parseInline( $line );
            }
        }

        if ( $self->question === '' || count( $self->answers ) < 2 ) {
            return wfMessage( 'wikipoll-empty' )->parse();
        }

        if ( $self->hideResults && !$self->end ) {
            return wfMessage( 'wikipoll-results-hidden-but-no-end' )->parse();
        }

        if ( $self->emailVotes !== false && $self->emailVotes < 1 ) {
            $self->emailVotes = false;
        }

        return $self;
    }

    public function getId(): string {
        return (string)$this->id;
    }

    private function parseInline( string $text ): string {
        if ( $text === '' ) {
            return '';
        }

        if ( !$this->looksLikeMarkup( $text ) ) {
            return htmlspecialchars( $text );
        }

        try {
            $html = $this->parser->recursiveTagParse( $text );
            $html = preg_replace( '#^<p>(.*)</p>$#sD', '$1', $html ) ?? $html;
            return trim( str_replace( [ "\r", "\n" ], '', $html ) );
        } catch ( \Throwable $e ) {
            LoggerFactory::getInstance( 'Polls' )->warning(
                'Failed to parse poll inline markup, falling back to escaped text',
                [
                    'exception' => $e,
                    'pollId' => $this->id,
                    'title' => $this->getCurrentTitle() ? $this->getCurrentTitle()->getPrefixedText() : null,
                    'text' => mb_substr( $text, 0, 500 ),
                ]
            );
            return htmlspecialchars( $text );
        }
    }

    private function looksLikeMarkup( string $text ): bool {
        return str_contains( $text, '[[' )
            || str_contains( $text, '{{' )
            || str_contains( $text, '<' )
            || str_contains( $text, '[' )
            || str_contains( $text, "''" );
    }

    private function getReplica(): IReadableDatabase {
        return MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
    }

    private function getPrimary(): IDatabase {
        return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
    }

    private function getCurrentTitle(): ?Title {
        return $this->parser->getTitle() ?: RequestContext::getMain()->getTitle();
    }

    private function getCurrentOutput(): OutputPage {
        return RequestContext::getMain()->getOutput();
    }

    private function isPollClosed(): bool {
        return $this->end !== null && date( 'Y-m-d' ) >= $this->end;
    }

    private function isCurrentUserRegistered(): bool {
        return RequestContext::getMain()->getUser()->isRegistered();
    }

    private function userWhereSql( IDatabase $db ): string {
        $conditions = [ 'poll_user = ' . $db->addQuotes( $this->username ) ];
        if ( $this->restrictIp ) {
            $conditions[] = 'poll_ip = ' . $db->addQuotes( $this->userIp );
        }
        return '(' . implode( ' OR ', $conditions ) . ')';
    }

    public function getUserVotes(): array {
        if ( $this->userVotes !== null ) {
            return $this->userVotes;
        }

        $dbr = $this->getReplica();
        $res = $dbr->select(
            'poll_vote',
            [ 'poll_answer' ],
            [ 'poll_id' => $this->id, $this->userWhereSql( $dbr ) ],
            __METHOD__
        );

        $this->userVotes = [];
        foreach ( $res as $row ) {
            $this->userVotes[] = (int)$row->poll_answer;
        }

        return $this->userVotes;
    }

    public function render(): string {
        $html = '';
        if ( $this->tooManyVotes ) {
            $html .= Html::rawElement( 'div', [ 'class' => 'polls-message polls-message-error' ], wfMessage( 'wikipoll-too-many-votes' )->parse() );
        }

        $html .= $this->htmlQuestion();
        $userVotes = $this->getUserVotes();

        if ( $this->authorized !== self::POLL_UNAUTH && !$this->isCurrentUserRegistered() ) {
            if ( $this->authorized === self::POLL_AUTH_DISPLAY ) {
                return $html . Html::rawElement( 'div', [ 'class' => 'polls-message polls-message-error' ], wfMessage( 'wikipoll-must-login' )->parse() );
            }

            $html .= $this->openResults ? $this->htmlResults( false ) : $this->htmlOptions();
            $html .= Html::rawElement( 'div', [ 'class' => 'polls-message polls-message-error' ], wfMessage( 'wikipoll-must-login-to-vote' )->parse() );
            return $html;
        }

        if ( $this->isPollClosed() || $this->openResults ) {
            $html .= $this->htmlResults( true );
        } elseif ( ( $this->isChecks && $userVotes === [] ) || count( $userVotes ) < $this->points ) {
            $html .= $this->htmlFormVote();
            return Html::rawElement( 'div', [ 'class' => 'polls' ], $html );
        } elseif ( !$this->hideResults ) {
            $html .= $this->htmlResults( false );
        } else {
            $html .= $this->htmlOptions();
            $html .= $this->htmlTotal();
            return Html::rawElement( 'div', [ 'class' => 'polls' ], $html );
        }

        if ( $this->revote && !$this->isPollClosed() ) {
            $html .= Html::element(
                'a',
                [
                    'class' => 'polls-recall-link',
                    'href' => $this->getFormAction() . '?poll-ID=' . rawurlencode( (string)$this->id ) . '&recall=1&pollToken=' . rawurlencode( RequestContext::getMain()->getUser()->getEditToken( 'poll-' . $this->id ) ) . '#poll-' . $this->id
                ],
                wfMessage( 'wikipoll-recall' )->text()
            );
        }

        return Html::rawElement( 'div', [ 'class' => 'polls' ], $html );
    }

    public function handlePostData( ?Title $title ): void {
        $request = RequestContext::getMain()->getRequest();
        if ( !$request->wasPosted() && !$request->getBool( 'recall' ) ) {
            return;
        }

        if ( $request->getText( 'poll-ID' ) !== $this->id || $this->isPollClosed() ) {
            return;
        }

        $user = RequestContext::getMain()->getUser();
        $token = $request->getVal( 'pollToken' );
        if ( !$user->matchEditToken( $token ?? '', 'poll-' . $this->id ) ) {
            return;
        }

        $dbw = $this->getPrimary();
        $anchorUrl = ( $title ?: $this->getCurrentTitle() )->getFullURL() . '#poll-' . $this->id;

        if ( $request->getBool( 'recall' ) && $this->revote ) {
            $dbw->delete(
                'poll_vote',
                [ 'poll_id' => $this->id, $this->userWhereSql( $dbw ) ],
                __METHOD__
            );
            $this->getCurrentOutput()->redirect( $anchorUrl );
            return;
        }

        if ( !$request->getCheck( 'vote' ) ) {
            return;
        }

        $votes = $request->getArray( 'answers' );
        if ( $votes === null ) {
            $oneVote = $request->getInt( 'answers', 0 );
            $votes = $oneVote ? [ $oneVote ] : [];
        }

        $votes = array_values( array_filter( array_map( 'intval', $votes ), function ( int $vote ): bool {
            return $vote >= 1 && $vote <= count( $this->answers );
        } ) );

        $existingVotes = $this->getUserVotes();
        if ( $votes === [] ) {
            return;
        }

        if ( !$this->isChecks && count( $votes ) + count( $existingVotes ) > $this->points ) {
            $this->tooManyVotes = true;
            return;
        }

        if ( $this->isChecks ) {
            $votes = array_values( array_unique( $votes ) );
            $dbw->delete(
                'poll_vote',
                [ 'poll_id' => $this->id, $this->userWhereSql( $dbw ) ],
                __METHOD__
            );
        }

        $timestamp = $dbw->timestamp();
        $rows = [];
        foreach ( $votes as $vote ) {
            $rows[] = [
                'poll_id' => $this->id,
                'poll_user' => $this->username,
                'poll_ip' => $this->userIp,
                'poll_answer' => $vote,
                'poll_date' => $timestamp,
            ];
        }

        if ( $rows !== [] ) {
            $dbw->insert( 'poll_vote', $rows, __METHOD__ );
        }

        $this->userVotes = null;
        if ( $this->emailVotes !== false && count( $votes ) + count( $existingVotes ) >= $this->emailVotes && $title ) {
            $this->notify( count( $votes ) + count( $existingVotes ), $title );
        }

        $this->getCurrentOutput()->redirect( $anchorUrl );
    }

    private function notify( int $newVotes, Title $title ): void {
        global $wgPasswordSender;

        $dbr = $this->getReplica();
        $from = new MailAddress( $wgPasswordSender, 'Polls' );
        $subject = wfMessage( 'wikipoll-email-subject', strip_tags( $this->question ), wfMessage( 'wikipoll-email-nvotes', $newVotes )->text() )->text();
        $body = wfMessage(
            'wikipoll-email-text',
            wfMessage( 'wikipoll-email-nvotes', $newVotes )->text(),
            strip_tags( $this->question ),
            $title->getPrefixedText(),
            $title->getFullURL(),
            (string)$this->emailVotes
        )->text();

        $res = $dbr->select(
            [ 'watchlist', 'user' ],
            [ 'user_email' ],
            [
                'wl_namespace' => $title->getNamespace(),
                'wl_title' => $title->getDBkey(),
                'user_id = wl_user',
                'user_email != ' . $dbr->addQuotes( '' ),
                'user_email_authenticated IS NOT NULL',
            ],
            __METHOD__
        );

        foreach ( $res as $row ) {
            UserMailer::send( new MailAddress( $row->user_email ), $from, $subject, $body );
        }
    }

    private function getResults(): void {
        if ( $this->result !== null ) {
            return;
        }

        $dbr = $this->getReplica();
        $res = $dbr->select(
            'poll_vote',
            [ 'poll_answer', 'poll_user', 'votes' => 'COUNT(1)' ],
            [ 'poll_id' => $this->id ],
            __METHOD__,
            [ 'GROUP BY' => [ 'poll_answer', 'poll_user' ] ]
        );

        $this->result = array_fill( 0, count( $this->answers ), 0 );
        $this->voters = [];
        $this->total = 0;

        foreach ( $res as $row ) {
            $answerIndex = (int)$row->poll_answer - 1;
            if ( !isset( $this->result[$answerIndex] ) ) {
                continue;
            }

            $votes = (int)$row->votes;
            $this->result[$answerIndex] += $votes;
            $this->total += $votes;
            $this->voters[$answerIndex][$row->poll_user] = $votes;
        }
    }

    public function htmlQuestion(): string {
        return Html::rawElement(
            'p',
            [ 'class' => 'polls-question' ],
            Html::rawElement(
                'a',
                [
                    'id' => 'poll-' . $this->id,
                    'title' => 'ID: ' . $this->id,
                ],
                Html::rawElement( 'b', [], $this->question )
            )
        );
    }

    private function htmlResults( bool $showVoteForm ): string {
        $this->getResults();
        $currentUserVotes = $this->getUserVotes();
        $showVoteForm = $showVoteForm
            && !$this->isPollClosed()
            && ( $this->authorized === self::POLL_UNAUTH || $this->isCurrentUserRegistered() )
            && count( $currentUserVotes ) < $this->points
            && $this->openResults;

        $rows = '';
        $max = $this->result ? max( $this->result ) : 0;
        if ( !$this->total ) {
            $this->total = 1;
            $max = 1;
        }

        $iVoted = $this->userVotedFor();
        foreach ( $this->answers as $i => $answer ) {
            $count = $this->result[$i] ?? 0;
            $percentage = (int)round( $count * 100 / $this->total );
            $width = (int)round( $count * 100 / $max );

            $cells = '';
            if ( $showVoteForm ) {
                if ( $this->isChecks ) {
                    $cells .= Html::rawElement( 'td', [], Html::input( 'answers[]', (string)( $i + 1 ), 'checkbox', [ 'id' => 'poll-' . $this->id . '-res-' . $i ] ) );
                } else {
                    $cells .= Html::rawElement( 'td', [], $this->itemPoints( $i + 1 ) );
                }
            }

            $cells .= Html::rawElement( 'td', [ 'class' => 'polls-answer' ], $answer );
            $cells .= Html::element( 'td', [ 'class' => 'polls-count' ], (string)$count );
            $barWidth = $count > 0 ? max( 1, $width ) : 0;
            $cells .= Html::rawElement(
                'td',
                [ 'class' => 'polls-chart-cell' ],
                Html::rawElement(
                    'div',
                    [ 'class' => 'polls-bar-wrap' ],
                    Html::rawElement( 'span', [ 'class' => 'polls-bar', 'style' => 'width:' . $barWidth . 'px' ], '' ) .
                    Html::element( 'span', [ 'class' => 'polls-percent' ], $percentage . '%' )
                )
            );

            if ( $this->openVoters && !empty( $this->voters[$i] ) ) {
                $voterLinks = [];
                foreach ( $this->voters[$i] as $name => $votes ) {
                    $display = $name . ( $votes > 1 ? ' (' . $votes . ')' : '' );
                    $userTitle = Title::makeTitle( NS_USER, $name );
                    $voterLinks[] = Html::element( 'a', [ 'href' => $userTitle->getLocalURL() ], $display );
                }
                $cells .= Html::rawElement( 'td', [ 'class' => 'polls-voters' ], implode( ', ', $voterLinks ) );
            } elseif ( !empty( $iVoted[$i + 1] ) ) {
                $cells .= Html::rawElement( 'td', [ 'class' => 'polls-voters' ], wfMessage( 'wikipoll-points', $iVoted[$i + 1] )->parse() );
            }

            $rows .= Html::rawElement( 'tr', [], $cells );
        }

        $table = Html::rawElement( 'table', [ 'class' => 'polls-results-table' ], $rows );
        $wrapper = Html::rawElement(
            'div',
            [ 'class' => 'polls-results' ],
            Html::rawElement( 'div', [ 'class' => 'polls-results-inner' ], $table )
        );

        if ( $showVoteForm ) {
            if ( $this->isChecks ) {
                $wrapper = $this->formChecks( $wrapper );
            }
            $wrapper = $this->remainingPoints() . $wrapper;
        }

        return $wrapper;
    }

    private function htmlOptions(): string {
        $items = '';
        foreach ( $this->answers as $answer ) {
            $items .= Html::rawElement( 'li', [], $answer );
        }
        return Html::rawElement( 'ol', [ 'class' => 'polls-options' ], $items );
    }

    private function htmlTotal(): string {
        $dbr = $this->getReplica();
        $count = (int)$dbr->selectField(
            'poll_vote',
            'COUNT(DISTINCT poll_user)',
            [ 'poll_id' => $this->id ],
            __METHOD__
        );
        return Html::rawElement( 'div', [ 'class' => 'polls-total' ], wfMessage( 'wikipoll-voted-count', $count, $this->end ?? '' )->parse() );
    }

    private function itemPoints( int $num, string $label = '' ): string {
        $form = Html::hidden( 'poll-ID', $this->id );
        $form .= Html::hidden( 'pollToken', RequestContext::getMain()->getUser()->getEditToken( 'poll-' . $this->id ) );
        $form .= Html::hidden( 'answers', (string)$num );
        $form .= Html::submitButton( '+', [ 'name' => 'vote', 'class' => 'polls-plus-button' ] );
        if ( $label !== '' ) {
            $form .= '&nbsp;' . $label;
        }

        return Html::rawElement( 'form', [ 'action' => $this->getFormAction(), 'method' => 'post' ], $form );
    }

    private function formChecks( string $html ): string {
        $form = Html::hidden( 'poll-ID', $this->id );
        $form .= Html::hidden( 'pollToken', RequestContext::getMain()->getUser()->getEditToken( 'poll-' . $this->id ) );
        $form .= $html;
        $form .= Html::submitButton( wfMessage( 'wikipoll-submit' )->text(), [ 'name' => 'vote', 'class' => 'mw-htmlform-submit' ] );
        return Html::rawElement( 'form', [ 'action' => $this->getFormAction(), 'method' => 'post' ], $form );
    }

    private function remainingPoints(): string {
        $usedVotes = $this->getUserVotes();
        $message = '';

        if ( $this->openVoters ) {
            $message .= Html::rawElement( 'div', [ 'class' => 'polls-message polls-message-warning' ], wfMessage( 'wikipoll-warning-open' )->parse() );
        }

        if ( !$this->isChecks && $this->points > 1 ) {
            $message .= Html::rawElement(
                'div',
                [ 'class' => 'polls-message polls-message-info' ],
                wfMessage( 'wikipoll-remaining', $this->points - count( $usedVotes ) )->parse()
            );
        }

        return $message;
    }

    private function userVotedFor(): array {
        $voted = [];
        foreach ( $this->getUserVotes() as $answer ) {
            $voted[$answer] = ( $voted[$answer] ?? 0 ) + 1;
        }
        return $voted;
    }

    private function htmlFormVote(): string {
        $list = '';
        $iVoted = $this->userVotedFor();

        foreach ( $this->answers as $i => $label ) {
            if ( !empty( $iVoted[$i + 1] ) ) {
                $label .= wfMessage( 'wikipoll-points', $iVoted[$i + 1] )->parse();
            }

            if ( $this->isChecks ) {
                $id = 'poll-' . $this->id . '-choice-' . $i;
                $item = Html::input( 'answers[]', (string)( $i + 1 ), 'checkbox', [ 'id' => $id ] );
                $item .= '&nbsp;' . Html::rawElement( 'label', [ 'for' => $id ], $label );
            } else {
                $item = $this->itemPoints( $i + 1, $label );
            }

            $list .= Html::rawElement( 'li', [], $item );
        }

        $list = Html::rawElement( 'ul', [ 'class' => 'polls-vote-list' ], $list );
        if ( $this->isChecks ) {
            $list = $this->formChecks( $list );
        }

        return $this->remainingPoints() . $list;
    }

    public function htmlAdmin(): string {
        $this->getResults();
        $html = $this->htmlFlags();
        $html .= $this->htmlQuestion();

        $oldOpen = $this->openVoters;
        $this->openVoters = true;
        $html .= $this->htmlResults( false );
        $this->openVoters = $oldOpen;
        $html .= $this->htmlVotesTable();

        return Html::rawElement( 'div', [ 'class' => 'polls polls-admin' ], $html );
    }

    private function htmlFlags(): string {
        $flags = [];
        $title = $this->getCurrentTitle();
        if ( $title ) {
            $flags[] = wfMessage( 'wikipoll-flags-title', $title->getPrefixedText() )->parse();
        }
        $flags[] = wfMessage( 'wikipoll-flags-id', $this->id )->parse();
        $flags[] = wfMessage( $this->unsafe ? 'wikipoll-flags-unsafe' : 'wikipoll-flags-safe' )->parse();
        $flags[] = wfMessage( $this->uniqueId ? 'wikipoll-flags-unique' : 'wikipoll-flags-global' )->parse();
        $flags[] = wfMessage( $this->isChecks ? 'wikipoll-flags-checks' : ( $this->points === 1 ? 'wikipoll-flags-alternative' : 'wikipoll-flags-points' ), $this->points )->parse();
        $flags[] = wfMessage( !$this->authorized ? 'wikipoll-flags-unauth' : ( $this->authorized === self::POLL_AUTH_VOTE ? 'wikipoll-flags-auth-vote' : 'wikipoll-flags-auth-display' ) )->parse();
        $flags[] = wfMessage( $this->restrictIp ? 'wikipoll-flags-ip-enabled' : 'wikipoll-flags-ip-disabled' )->parse();
        $flags[] = wfMessage( $this->openVoters ? 'wikipoll-flags-voters-open' : 'wikipoll-flags-voters-closed' )->parse();
        $flags[] = wfMessage( $this->openResults ? 'wikipoll-flags-results-open' : 'wikipoll-flags-results-closed' )->parse();
        $flags[] = wfMessage( $this->revote ? 'wikipoll-flags-revote' : 'wikipoll-flags-no-revote' )->parse();
        if ( $this->end ) {
            $flags[] = wfMessage( $this->hideResults ? 'wikipoll-flags-end-hidden' : 'wikipoll-flags-end-shown', $this->end )->parse();
        }

        $items = '';
        foreach ( $flags as $flag ) {
            $items .= Html::rawElement( 'li', [], $flag );
        }

        return Html::rawElement( 'ul', [ 'class' => 'polls-flags' ], $items );
    }

    private function htmlVotesTable(): string {
        $dbr = $this->getReplica();
        $res = $dbr->select(
            'poll_vote',
            [ 'poll_date', 'poll_user', 'poll_ip', 'poll_answer' ],
            [ 'poll_id' => $this->id ],
            __METHOD__,
            [ 'ORDER BY' => 'poll_date' ]
        );

        $header = Html::rawElement( 'tr', [],
            Html::element( 'th', [], wfMessage( 'wikipoll-col-date' )->text() ) .
            Html::element( 'th', [], wfMessage( 'wikipoll-col-user' )->text() ) .
            Html::element( 'th', [], wfMessage( 'wikipoll-col-ip' )->text() ) .
            Html::element( 'th', [], wfMessage( 'wikipoll-col-answer' )->text() )
        );

        $rows = $header;
        $anonymous = wfMessage( 'wikipoll-anonymous' )->text();
        foreach ( $res as $row ) {
            $user = ( $row->poll_ip === $row->poll_user ) ? $anonymous : $row->poll_user;
            $rows .= Html::rawElement( 'tr', [],
                Html::element( 'td', [], (string)$row->poll_date ) .
                Html::element( 'td', [], (string)$user ) .
                Html::element( 'td', [], (string)$row->poll_ip ) .
                Html::element( 'td', [], (string)$row->poll_answer )
            );
        }

        return Html::rawElement( 'table', [ 'class' => 'wikitable polls-admin-table' ], $rows );
    }

    private function getFormAction(): string {
        $title = $this->getCurrentTitle();
        return $title ? $title->getLocalURL() : '';
    }
}
