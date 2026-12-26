<?php

declare(strict_types=1);

namespace Wowie\Api;

use PDO;
use Throwable;
use Wowie\Api\Auth\ArcadeAccess;
use Wowie\Api\Auth\AuthService;
use Wowie\Api\Backgammon\BackgammonRepository;
use Wowie\Api\Auth\JwtService;
use Wowie\Api\Auth\OAuthService;
use Wowie\Api\Chess\ChessEngine;
use Wowie\Api\Chess\ChessIdentityService;
use Wowie\Api\Chess\ChessRepository;
use Wowie\Api\Checkers\CheckersRepository;
use Wowie\Api\Clue\ClueRepository;
use Wowie\Api\Clue\Mansion;
use Wowie\Api\GuessWho\GuessWhoRepository;
use Wowie\Api\Hearthmere\HearthmereRepository;
use Wowie\Api\Mahjong\MahjongRepository;
use Wowie\Api\Blokus\BlokusRepository;
use Wowie\Api\Collectibles\CollectibleCollectionRepository;
use Wowie\Api\Collectibles\CollectiblesRepository;
use Wowie\Api\Content\ContentRepository;
use Wowie\Api\Content\ScryfallClient;
use Wowie\Api\Http\Request;
use Wowie\Api\Http\Response;
use Wowie\Api\Poe2\Poe2BuildRepository;
use Wowie\Api\Poe2\Poe2TreeRepository;
use Wowie\Api\Risk\RiskRepository;
use Wowie\Api\Stratego\StrategoEngine;
use Wowie\Api\Stratego\StrategoRepository;
use Wowie\Api\Trivia\TriviaIdentityService;
use Wowie\Api\Trivia\TriviaRepository;
use Wowie\Api\Wedding\WeddingRegistryCatalog;
use Wowie\Api\Wedding\WeddingRegistryRepository;

final class Application
{
    private readonly AuthService $auth;
    private readonly OAuthService $oauth;
    private readonly ContentRepository $content;
    private readonly CollectiblesRepository $collectibles;
    private readonly CollectibleCollectionRepository $collection;
    private readonly ScryfallClient $scryfall;
    private readonly ChessRepository $chess;
    private readonly BackgammonRepository $backgammon;
    private readonly MahjongRepository $mahjong;
    private readonly CheckersRepository $checkers;
    private readonly ClueRepository $clue;
    private readonly HearthmereRepository $hearthmere;
    private readonly GuessWhoRepository $guessWho;
    private readonly BlokusRepository $blokus;
    private readonly ChessIdentityService $chessGuests;
    private readonly TriviaIdentityService $triviaGuests;
    private readonly TriviaRepository $trivia;
    private readonly RiskRepository $risk;
    private readonly StrategoRepository $stratego;
    private readonly Poe2BuildRepository $poe2Builds;
    private readonly Poe2TreeRepository $poe2Tree;
    private readonly WeddingRegistryRepository $weddingRegistry;
    /** @var array<string, string> */
    private array $chessIdentityResponseHeaders = [];
    /** @var array<string, string|list<string>> Headers that must survive an auth error response, such as an expired refresh cookie. */
    private array $authResponseHeaders = [];

    private const AUTH_MODE_HEADER = 'x-wowie-auth-mode';
    private const REFRESH_COOKIE_NAME = 'wowie_refresh';
    private const REFRESH_COOKIE_PATH = '/api/v1/auth';

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
    ) {
        $this->auth = new AuthService($pdo, new JwtService($config), $config);
        $this->oauth = new OAuthService($pdo, $this->auth, $config);
        $this->content = new ContentRepository($pdo);
        $this->collectibles = new CollectiblesRepository($pdo);
        $this->collection = new CollectibleCollectionRepository($pdo);
        $this->scryfall = new ScryfallClient();
        $this->chess = new ChessRepository($pdo, new ChessEngine());
        $this->backgammon = new BackgammonRepository($pdo);
        $this->mahjong = new MahjongRepository($pdo);
        $this->checkers = new CheckersRepository($pdo);
        $this->clue = new ClueRepository($pdo);
        $this->hearthmere = new HearthmereRepository($pdo);
        $this->guessWho = new GuessWhoRepository($pdo);
        $this->blokus = new BlokusRepository($pdo);
        $this->chessGuests = new ChessIdentityService($pdo);
        $this->triviaGuests = new TriviaIdentityService($pdo);
        $this->trivia = new TriviaRepository($pdo);
        $this->risk = new RiskRepository($pdo);
        $this->stratego = new StrategoRepository($pdo, new StrategoEngine());
        $this->poe2Builds = new Poe2BuildRepository($pdo);
        $this->poe2Tree = new Poe2TreeRepository($pdo);
        $this->weddingRegistry = new WeddingRegistryRepository($pdo);
    }

    public function handle(Request $request): Response
    {
        $requestId = preg_replace('/[^a-zA-Z0-9._-]/', '', $request->header('x-request-id') ?? '') ?: bin2hex(random_bytes(8));
        $this->chessIdentityResponseHeaders = [];
        $this->authResponseHeaders = [];
        try {
            $response = $request->method === 'OPTIONS'
                ? Response::empty()
                : $this->dispatch($request);
        } catch (ApiException $error) {
            $payload = [
                'error' => $error->errorCode,
                'message' => $error->getMessage(),
                'request_id' => $requestId,
            ];
            if ($error->details !== []) {
                $payload['details'] = $error->details;
            }
            $response = Response::json($payload, $error->status);
        } catch (Throwable $error) {
            error_log("wowiekowie API request {$requestId} failed: {$error}");
            $payload = [
                'error' => 'internal_error',
                'message' => 'The API could not complete the request.',
                'request_id' => $requestId,
            ];
            if ($this->config->boolean('WOWIE_DEBUG', false)) {
                $payload['details'] = ['exception' => $error->getMessage()];
            }
            $response = Response::json($payload, 500);
        }

        return $response->withHeaders([
            ...$this->corsHeaders($request),
            'X-Request-ID' => $requestId,
            'X-Content-Type-Options' => 'nosniff',
            ...$this->chessIdentityResponseHeaders,
            ...$this->authResponseHeaders,
        ]);
    }

    private function dispatch(Request $request): Response
    {
        if ($request->method === 'GET' && $request->path === '/') {
            return Response::json([
                'name' => 'wowiekowie API',
                'version' => 'v1',
                'status' => 'ready',
                'health' => '/health',
                'authentication' => [
                    'register' => '/v1/auth/register',
                    'login' => '/v1/auth/login',
                    'refresh' => '/v1/auth/refresh',
                    'oauth' => ['/v1/auth/oauth/google/start', '/v1/auth/oauth/github/start'],
                ],
                'resources' => ['/v1/recipes', '/v1/magic/decks', '/v1/magic/guides', '/v1/games', '/v1/music', '/v1/videos', '/v1/books', '/v1/collectibles', '/v1/collectibles/collection', '/v1/backgammon/games', '/v1/mahjong/games', '/v1/blokus/games', '/v1/checkers/games', '/v1/clue/games', '/v1/hearthmere/games', '/v1/guess-who/games', '/v1/trivia/rooms', '/v1/risk/games', '/v1/poe2/tree', '/v1/poe2/builds'],
            ]);
        }

        if ($request->method === 'GET' && $request->path === '/health') {
            $this->pdo->query('SELECT 1')->fetchColumn();
            return Response::json([
                'status' => 'ok',
                'service' => 'api.wowiekowie.com',
                'database' => 'ok',
                'revision' => $this->config->deploymentRevision(),
                'time' => gmdate(DATE_ATOM),
            ]);
        }

        if ($request->method === 'GET' && $request->path === '/v1/magic/cards/search') {
            $query = trim((string) ($request->query['q'] ?? ''));
            if ($query === '') {
                throw new ApiException(422, 'validation_error', 'q is required.', [
                    'q' => 'Provide a card search query.',
                ]);
            }

            return Response::json($this->scryfall->search($query));
        }

        if ($request->method === 'GET' && $request->path === '/v1/collectibles') {
            $query = trim((string) ($request->query['q'] ?? ''));
            if ($query !== '') {
                $query = preg_match('/^.{0,100}/us', $query, $queryMatch) === 1
                    ? $queryMatch[0]
                    : substr($query, 0, 100);
            }
            $brand = trim((string) ($request->query['brand'] ?? ''));
            if ($brand !== '' && !in_array($brand, ['skullpanda', 'nommi', 'sonny-angel', 'pop-bean'], true)) {
                throw new ApiException(422, 'validation_error', 'brand must be skullpanda, nommi, sonny-angel, or pop-bean.', [
                    'brand' => 'Use skullpanda, nommi, sonny-angel, or pop-bean.',
                ]);
            }
            $sort = trim((string) ($request->query['sort'] ?? 'name-asc'));
            $sorts = ['name-asc', 'name-desc', 'price-asc', 'price-desc', 'newest', 'oldest'];
            if (!in_array($sort, $sorts, true)) {
                throw new ApiException(422, 'validation_error', 'sort is not supported.', [
                    'sort' => 'Use name-asc, name-desc, price-asc, price-desc, newest, or oldest.',
                ]);
            }
            // year and series take comma lists; no year (or "all") means every year.
            $years = [];
            foreach (explode(',', strtolower((string) ($request->query['year'] ?? 'all'))) as $token) {
                $token = trim($token);
                if ($token === '' || $token === 'all') continue;
                if ($token !== 'unknown' && preg_match('/^(?:19|20)[0-9]{2}$/', $token) !== 1) {
                    throw new ApiException(422, 'validation_error', 'year must be all, unknown, or four-digit years, comma separated.', [
                        'year' => 'Use all, unknown, or years such as 2025,2026.',
                    ]);
                }
                if (!in_array($token, $years, true)) $years[] = $token;
            }
            $series = [];
            foreach (explode(',', (string) ($request->query['series'] ?? '')) as $token) {
                $token = trim($token);
                if ($token === '') continue;
                if (preg_match('/^[A-Za-z0-9:._-]{1,200}$/', $token) !== 1 || count($series) >= 50) {
                    throw new ApiException(422, 'validation_error', 'series must be up to 50 set ids, comma separated.', [
                        'series' => 'Use set ids from meta.facets.series.',
                    ]);
                }
                if (!in_array($token, $series, true)) $series[] = $token;
            }
            $limit = max(1, min(100, isset($request->query['limit']) ? (int) $request->query['limit'] : 48));
            $offset = max(0, isset($request->query['offset']) ? (int) $request->query['offset'] : 0);
            $result = $this->collectibles->search(
                $query === '' ? null : $query,
                $brand === '' ? null : $brand,
                $sort,
                $limit,
                $offset,
                $years,
                $series,
            );

            return Response::json([
                'data' => $result['items'],
                'meta' => [
                    'limit' => $limit,
                    'offset' => $offset,
                    'sort' => $sort,
                    'count' => count($result['items']),
                    'total' => $result['total'],
                    'last_synced_at' => $result['last_synced_at'],
                    'year' => $years === [] ? 'all' : implode(',', $years),
                    'series' => $result['series'],
                    'facets' => $result['facets'],
                ],
            ]);
        }

        if ($request->method === 'POST'
            && in_array($request->path, ['/v1/auth/register', '/v1/auth/login', '/v1/auth/refresh', '/v1/auth/logout'], true)
            && $this->isCookieAuthMode($request)
        ) {
            return $this->dispatchBrowserAuth($request);
        }
        if ($request->method === 'POST' && $request->path === '/v1/auth/register') {
            return Response::json($this->auth->register($request->json(), $request->remoteAddress, $request->header('user-agent')), 201);
        }
        if ($request->method === 'POST' && $request->path === '/v1/auth/login') {
            return Response::json($this->auth->login($request->json(), $request->remoteAddress, $request->header('user-agent')));
        }
        if ($request->method === 'POST' && $request->path === '/v1/auth/refresh') {
            $body = $request->json();
            return Response::json($this->auth->refresh((string) ($body['refresh_token'] ?? ''), $request->remoteAddress, $request->header('user-agent')));
        }
        if ($request->method === 'POST' && $request->path === '/v1/auth/logout') {
            $body = $request->json();
            $this->auth->logout((string) ($body['refresh_token'] ?? ''));
            return Response::empty();
        }
        if ($request->method === 'GET' && $request->path === '/v1/auth/me') {
            return Response::json(['user' => $this->auth->authenticatedUser($request->bearerToken())]);
        }

        if ($request->method === 'GET' && preg_match('#^/v1/auth/oauth/(google|github)/start$#', $request->path, $matches)) {
            return Response::json($this->oauth->start($matches[1], $request->query['return_to'] ?? null));
        }
        if ($request->method === 'GET' && preg_match('#^/v1/auth/oauth/(google|github)/callback$#', $request->path, $matches)) {
            if (isset($request->query['error'])) {
                throw new ApiException(400, 'oauth_denied', 'The OAuth provider did not authorize the request.');
            }
            return Response::json($this->oauth->complete(
                $matches[1],
                $request->query['code'] ?? '',
                $request->query['state'] ?? '',
                $request->remoteAddress,
                $request->header('user-agent'),
            ));
        }

        $chessResponse = $this->dispatchChess($request);
        if ($chessResponse !== null) {
            return $chessResponse;
        }

        $blokusResponse = $this->dispatchBlokus($request);
        if ($blokusResponse !== null) {
            return $blokusResponse;
        }

        $backgammonResponse = $this->dispatchBackgammon($request);
        if ($backgammonResponse !== null) {
            return $backgammonResponse;
        }

        $mahjongResponse = $this->dispatchMahjong($request);
        if ($mahjongResponse !== null) {
            return $mahjongResponse;
        }

        $checkersResponse = $this->dispatchCheckers($request);
        if ($checkersResponse !== null) {
            return $checkersResponse;
        }

        $clueResponse = $this->dispatchClue($request);
        if ($clueResponse !== null) {
            return $clueResponse;
        }

        $hearthmereResponse = $this->dispatchHearthmere($request);
        if ($hearthmereResponse !== null) {
            return $hearthmereResponse;
        }

        $guessWhoResponse = $this->dispatchGuessWho($request);
        if ($guessWhoResponse !== null) {
            return $guessWhoResponse;
        }

        $triviaResponse = $this->dispatchTrivia($request);
        if ($triviaResponse !== null) {
            return $triviaResponse;
        }

        $riskResponse = $this->dispatchRisk($request);
        if ($riskResponse !== null) {
            return $riskResponse;
        }

        $strategoResponse = $this->dispatchStratego($request);
        if ($strategoResponse !== null) {
            return $strategoResponse;
        }

        $poe2Response = $this->dispatchPoe2($request);
        if ($poe2Response !== null) {
            return $poe2Response;
        }

        $collectionResponse = $this->dispatchCollection($request);
        if ($collectionResponse !== null) {
            return $collectionResponse;
        }

        $weddingRegistryResponse = $this->dispatchWeddingRegistry($request);
        if ($weddingRegistryResponse !== null) {
            return $weddingRegistryResponse;
        }

        $contentRoute = $this->contentRoute($request->path);
        if ($contentRoute !== null) {
            [$resource, $slug, $isV1] = $contentRoute;
            if ($request->method === 'GET') {
                if ($slug !== null) {
                    $item = $this->content->find($resource, $slug);
                    return Response::json($isV1 ? ['data' => $item] : $item);
                }
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $items = $this->content->list($resource, $limit, $offset);
                return Response::json($isV1 ? [
                    'data' => $items,
                    'meta' => ['limit' => max(1, min(100, $limit)), 'offset' => max(0, $offset), 'count' => count($items)],
                ] : $items);
            }

            if (!$isV1) {
                throw new ApiException(405, 'method_not_allowed', 'Writes are available only through the versioned API.');
            }
            $user = $this->auth->authenticatedUser($request->bearerToken());
            // Book recommendations are admin-only; every other content resource keeps editor access.
            $this->auth->requireAnyRole($user, $resource === 'books' ? ['admin'] : ['admin', 'editor']);

            if ($request->method === 'POST' && $slug === null) {
                $saved = $this->content->save($resource, $request->json(), (string) $user['id']);
                return Response::json(['data' => $saved['item']], $saved['created'] ? 201 : 200);
            }
            if ($request->method === 'PUT' && $slug !== null) {
                $input = $request->json();
                $input['slug'] = $slug;
                $saved = $this->content->save($resource, $input, (string) $user['id']);
                return Response::json(['data' => $saved['item']], $saved['created'] ? 201 : 200);
            }
            if ($request->method === 'DELETE' && $slug !== null) {
                $this->content->delete($resource, $slug);
                return Response::empty();
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this resource.');
        }

        throw new ApiException(404, 'not_found', 'The requested API endpoint does not exist.');
    }

    private function dispatchChess(Request $request): ?Response
    {
        if ($request->path === '/v1/chess/leaderboard') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 25;
                $leaderboard = $this->chess->leaderboard($limit);
                return $this->withChessIdentity(Response::json([
                    'data' => $leaderboard,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'count' => count($leaderboard),
                        'king' => $leaderboard[0] ?? null,
                    ],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the chess leaderboard.');
        }

        if ($request->path === '/v1/chess/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $games = $this->chess->listGamesForIdentity($identity, $limit, $offset);
                return $this->withChessIdentity(Response::json([
                    'data' => $games,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'offset' => max(0, $offset),
                        'count' => count($games),
                    ],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->createGame($request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for chess games.');
        }

        if ($request->path === '/v1/chess/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_error', 'display_name must contain between 1 and 40 characters.', [
                        'display_name' => 'Provide a display_name string between 1 and 40 characters.',
                    ]);
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_error', 'display_name must contain between 1 and 40 characters.', [
                        'display_name' => 'Provide a display_name string between 1 and 40 characters.',
                    ]);
                }

                $identity['guest_profile'] = $this->chessGuests->updateDisplayName((string) $identity['guest_profile']['id'], $displayName);
                $this->chess->updateGuestProfileSeatDisplayName((string) $identity['guest_profile']['id'], (string) $identity['guest_profile']['display_name']);
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the chess profile.');
        }

        if ($request->method === 'POST' && $request->path === '/v1/chess/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            $body = $request->json();
            return $this->withChessIdentity(Response::json([
                'data' => $this->chess->claimLink((string) ($body['token'] ?? ''), $identity),
            ]), $identity);
        }
        if ($request->method === 'POST' && preg_match('#^/v1/chess/links/([A-Za-z0-9_-]+)/claim$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            return $this->withChessIdentity(Response::json([
                'data' => $this->chess->claimLink($matches[1], $identity),
            ]), $identity);
        }
        if ($request->method === 'POST' && $request->path === '/v1/chess/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            $body = $request->json();
            return $this->withChessIdentity(Response::json([
                'data' => $this->chess->rejoinSeat(
                    (string) ($body['token'] ?? ''),
                    $identity,
                    isset($body['game_id']) ? (string) $body['game_id'] : null,
                ),
            ]), $identity);
        }
        if ($request->method === 'POST' && preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})/rejoin$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $body = $request->json();
            return $this->withChessIdentity(Response::json([
                'data' => $this->chess->rejoinSeat((string) ($body['token'] ?? ''), $identity, $matches[1]),
            ]), $identity);
        }

        if (preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->findGame($matches[1], $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this chess game.');
        }

        if (preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})/resign$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->resign($matches[1], $request->json(), $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for chess resignations.');
        }

        if (preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})/takeback$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->requestTakeback($matches[1], $identity),
                ]), $identity);
            }
            if ($request->method === 'DELETE') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->cancelTakeback($matches[1], $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for chess takebacks.');
        }

        if (preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})/moves/promotions$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $promotions = $this->chess->promotionOptions(
                    $matches[1],
                    (string) ($request->query['from'] ?? ''),
                    (string) ($request->query['to'] ?? ''),
                );
                return $this->withChessIdentity(Response::json([
                    'data' => $promotions,
                    'meta' => ['count' => count($promotions)],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for chess promotion options.');
        }

        if (preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})/moves$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $moves = $this->chess->moveHistory($matches[1]);
                return $this->withChessIdentity(Response::json([
                    'data' => $moves,
                    'meta' => ['count' => count($moves)],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->submitMove($matches[1], $request->json(), $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for chess move history.');
        }

        if (preg_match('#^/v1/chess/games/([A-Fa-f0-9-]{36})/links$#', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->chess->createLink($matches[1], $request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for chess invitation links.');
        }

        return null;
    }

    private function dispatchRisk(Request $request): ?Response
    {
        if ($request->path === '/v1/risk/games') {
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Risk games.');
            }
            $identity = $this->resolveChessIdentity($request);
            return $this->withChessIdentity(Response::json([
                'data' => $this->risk->createGame($request->json(), $identity),
            ], 201), $identity);
        }

        if ($request->path === '/v1/risk/links/claim') {
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Risk invitation claims.');
            }
            $identity = $this->resolveChessIdentity($request);
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token)) {
                throw new ApiException(404, 'link_not_found', 'That Risk invitation link does not exist.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->risk->claimLink($token, $identity),
            ]), $identity);
        }

        if (preg_match('#^/v1/risk/games/([^/]+)(?:/(links|start|state))?$#', $request->path, $matches)) {
            $action = $matches[2] ?? '';
            if ($request->method !== ($action === '' ? 'GET' : 'POST')) {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Risk resource.');
            }
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            if ($action === '') {
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                $game = $this->risk->findGame($publicId, $identity, $sinceVersion);
            } elseif ($action === 'links') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->risk->createLink($publicId, $identity),
                ], 201), $identity);
            } elseif ($action === 'start') {
                $game = $this->risk->startGame($publicId, $identity);
            } else {
                $game = $this->risk->postState($publicId, $request->json(), $identity);
            }
            return $this->withChessIdentity(Response::json(['data' => $game]), $identity);
        }

        return null;
    }

    private function dispatchStratego(Request $request): ?Response
    {
        if ($request->path === '/v1/stratego/games') {
            if ($request->method === 'GET') {
                $identity = $this->resolveChessIdentity($request);
                return $this->withChessIdentity(Response::json([
                    'data' => $this->stratego->listGamesForIdentity($identity, 100),
                ]), $identity);
            }
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Stratego games.');
            }
            $identity = $this->resolveChessIdentity($request);
            $body = $request->json();
            if (isset($body['creator_color'])
                && !in_array($body['creator_color'], ['red', 'blue', 'random'], true)) {
                throw new ApiException(422, 'validation_failed', 'creator_color must be red, blue or random.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->stratego->createGame($body, $identity),
            ], 201), $identity);
        }

        if ($request->path === '/v1/stratego/links/claim') {
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Stratego invitation claims.');
            }
            $identity = $this->resolveChessIdentity($request);
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->stratego->claimLink($token, $identity),
            ]), $identity);
        }

        if (preg_match('#^/v1/stratego/games/([^/]+)(?:/(links|setup|ready|moves|resign))?$#', $request->path, $matches)) {
            $action = $matches[2] ?? '';
            if ($request->method !== ($action === '' ? 'GET' : 'POST')) {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Stratego resource.');
            }
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            if ($action === '') {
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                $game = $this->stratego->findGame($publicId, $identity, $sinceVersion);
            } elseif ($action === 'links') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->stratego->createLink($publicId, $identity),
                ], 201), $identity);
            } elseif ($action === 'setup') {
                $body = $request->json();
                $placements = $body['placements'] ?? null;
                if (!is_array($placements) || !array_is_list($placements) || count($placements) > 100) {
                    throw new ApiException(422, 'validation_failed', 'placements must be an array of {square, rank} objects.');
                }
                foreach ($placements as $placement) {
                    if (!is_array($placement)
                        || !is_string($placement['square'] ?? null)
                        || !(is_string($placement['rank'] ?? null) || is_int($placement['rank'] ?? null))) {
                        throw new ApiException(422, 'validation_failed', 'Each placement must contain a square string and a rank code.');
                    }
                }
                $game = $this->stratego->submitSetup($publicId, ['placements' => $placements], $identity);
            } elseif ($action === 'ready') {
                $game = $this->stratego->markReady($publicId, $identity);
            } elseif ($action === 'moves') {
                $body = $request->json();
                $from = $body['from'] ?? null;
                $to = $body['to'] ?? null;
                if (!is_string($from) || !is_string($to) || trim($from) === '' || trim($to) === '') {
                    throw new ApiException(422, 'validation_failed', 'from and to must be board square strings.');
                }
                $expectedVersion = $body['expected_version'] ?? null;
                if ($expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
                    throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
                }
                $game = $this->stratego->submitMove($publicId, [
                    'from' => $from,
                    'to' => $to,
                    'expected_version' => $expectedVersion,
                ], $identity);
            } else {
                $game = $this->stratego->resign($publicId, $identity);
            }
            return $this->withChessIdentity(Response::json(['data' => $game]), $identity);
        }

        return null;
    }

    private function dispatchBlokus(Request $request): ?Response
    {
        if ($request->path === '/v1/blokus/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => ['games' => $this->blokus->listGamesForIdentity($identity)],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->blokus->createGame([], $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Blokus games.');
        }

        if ($request->path === '/v1/blokus/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->blokus->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the Blokus profile.');
        }

        if ($request->path === '/v1/blokus/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Blokus invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->blokus->claimLink($token, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/blokus/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Blokus rejoins.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->blokus->rejoinSeat($token, $identity),
            ]), $identity);
        }

        if (preg_match('#^/v1/blokus/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(moves))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $action = $matches[2] ?? '';
            if ($action === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Blokus game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                $token = $request->query['token'] ?? null;
                if ($token !== null && !is_string($token)) {
                    throw new ApiException(422, 'validation_failed', 'token must be a string.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->blokus->findGame($publicId, $identity, $sinceVersion, $token),
                ]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Blokus moves.');
            }
            $body = $request->json();
            $pieceId = $body['piece_id'] ?? null;
            $rotation = $body['rotation'] ?? null;
            $reflected = $body['reflected'] ?? null;
            $x = $body['x'] ?? null;
            $y = $body['y'] ?? null;
            $expectedVersion = $body['expected_version'] ?? null;
            if (!is_string($pieceId) || trim($pieceId) === ''
                || !is_int($rotation) || $rotation < 0 || $rotation > 3
                || !is_bool($reflected) || !is_int($x) || !is_int($y)
                || !is_int($expectedVersion) || $expectedVersion < 0) {
                throw new ApiException(422, 'validation_failed', 'A move requires piece_id, rotation 0 through 3, reflected, integer x/y, and a nonnegative expected_version.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->blokus->submitMove($publicId, $body, $identity),
            ]), $identity);
        }

        return null;
    }

    private function dispatchGuessWho(Request $request): ?Response
    {
        if ($request->path === '/v1/guess-who/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $games = $this->guessWho->listGamesForIdentity($identity, $limit, $offset);
                return $this->withChessIdentity(Response::json([
                    'data' => $games,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'offset' => max(0, $offset),
                        'count' => count($games),
                    ],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                $body = $request->json();
                if (isset($body['creator_color'])
                    && (!is_string($body['creator_color'])
                        || !in_array(strtolower(trim($body['creator_color'])), ['red', 'blue', 'random'], true))) {
                    throw new ApiException(422, 'validation_failed', 'creator_color must be red, blue or random.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->guessWho->createGame($body, $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Guess Who games.');
        }

        if ($request->path === '/v1/guess-who/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }

                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->guessWho->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the Guess Who profile.');
        }

        if ($request->path === '/v1/guess-who/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Guess Who invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->guessWho->claimLink($token, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/guess-who/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Guess Who rejoins.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            $gameId = $body['game_id'] ?? null;
            if ($gameId !== null
                && (!is_string($gameId)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $gameId) !== 1)) {
                throw new ApiException(422, 'validation_failed', 'game_id must be a Guess Who game id.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->guessWho->rejoinSeat($token, $identity, $gameId),
            ]), $identity);
        }

        if (preg_match('#^/v1/guess-who/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(questions|guesses|resign|links))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $action = $matches[2] ?? '';

            if ($action === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Guess Who game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->guessWho->findGame($publicId, $identity, $sinceVersion),
                ]), $identity);
            }

            if ($action === 'questions' || $action === 'guesses') {
                if ($request->method !== 'POST') {
                    throw new ApiException(405, 'method_not_allowed', sprintf(
                        'That method is not supported for Guess Who %s.',
                        $action,
                    ));
                }
                $body = $request->json();
                $field = $action === 'questions' ? 'question_id' : 'character_id';
                if (!is_string($body[$field] ?? null) || trim((string) $body[$field]) === '') {
                    throw new ApiException(422, 'validation_failed', $field . ' must be a non-empty string.');
                }
                $expectedVersion = $body['expected_version'] ?? null;
                if ($expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
                    throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
                }
                $game = $action === 'questions'
                    ? $this->guessWho->askQuestion($publicId, $body, $identity)
                    : $this->guessWho->guessCharacter($publicId, $body, $identity);
                return $this->withChessIdentity(Response::json(['data' => $game]), $identity);
            }

            if ($action === 'resign') {
                if ($request->method !== 'POST') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Guess Who resignations.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->guessWho->resign($publicId, $identity),
                ]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Guess Who invitation links.');
            }
            $body = $request->json();
            $type = $body['type'] ?? null;
            if (!is_string($type) || !in_array(strtolower(trim($type)), ['play', 'spectate'], true)) {
                throw new ApiException(422, 'validation_failed', 'type must be play or spectate.');
            }
            $expiresIn = $body['expires_in_seconds'] ?? null;
            if ($expiresIn !== null && (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > 2_592_000)) {
                throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->guessWho->createLink($publicId, $body, $identity),
            ], 201), $identity);
        }

        return null;
    }

    private function dispatchClue(Request $request): ?Response
    {
        if ($request->path === '/v1/clue/definition') {
            if ($request->method !== 'GET') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the Clue definition.');
            }
            return Response::json(['data' => Mansion::definition()]);
        }

        if ($request->path === '/v1/clue/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => ['display_name' => (string) $identity['guest_profile']['display_name']],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->clue->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => ['display_name' => (string) $identity['guest_profile']['display_name']],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the Clue profile.');
        }

        if ($request->path === '/v1/clue/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->clue->listGamesForIdentity($identity),
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->clue->createGame($request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Clue games.');
        }

        if ($request->path === '/v1/clue/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Clue invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->clue->claimLink($token, $body, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/clue/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Clue recovery.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            $gameId = $body['game_id'] ?? null;
            if ($gameId !== null
                && (!is_string($gameId)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $gameId) !== 1)) {
                throw new ApiException(422, 'validation_failed', 'game_id must be a Clue game id.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->clue->rejoinSeat($token, $identity, $gameId),
            ]), $identity);
        }

        if (preg_match('#^/v1/clue/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(actions|links))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $resource = $matches[2] ?? '';
            if ($resource === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Clue game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->clue->findGame($publicId, $identity, $sinceVersion),
                ]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', $resource === 'actions'
                    ? 'That method is not supported for Clue actions.'
                    : 'That method is not supported for Clue invitation links.');
            }
            $body = $request->json();
            if ($resource === 'actions') {
                $type = $body['type'] ?? null;
                $expectedVersion = $body['expected_version'] ?? null;
                if (!is_string($type) || trim($type) === '') {
                    throw new ApiException(422, 'validation_failed', 'type must name a Clue action.');
                }
                if (!is_int($expectedVersion) || $expectedVersion < 0) {
                    throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->clue->submitAction($publicId, $body, $identity),
                ]), $identity);
            }

            $expiresIn = $body['expires_in_seconds'] ?? null;
            if ($expiresIn !== null && (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > 2_592_000)) {
                throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->clue->createLink($publicId, $body, $identity),
            ], 201), $identity);
        }

        return null;
    }

    private function dispatchHearthmere(Request $request): ?Response
    {
        if ($request->path === '/v1/hearthmere/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => ['display_name' => (string) $identity['guest_profile']['display_name']],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->hearthmere->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => ['display_name' => (string) $identity['guest_profile']['display_name']],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the Hearthmere profile.');
        }

        if ($request->path === '/v1/hearthmere/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->hearthmere->listGamesForIdentity($identity),
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->hearthmere->createGame($request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Hearthmere games.');
        }

        if ($request->path === '/v1/hearthmere/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Hearthmere invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->hearthmere->claimLink($token, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/hearthmere/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Hearthmere recovery.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            $gameId = $body['game_id'] ?? null;
            if ($gameId !== null
                && (!is_string($gameId)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $gameId) !== 1)) {
                throw new ApiException(422, 'validation_failed', 'game_id must be a Hearthmere game id.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->hearthmere->rejoinSeat($token, $identity, $gameId),
            ]), $identity);
        }

        if (preg_match('#^/v1/hearthmere/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(actions|links))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $resource = $matches[2] ?? '';
            if ($resource === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Hearthmere game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->hearthmere->findGame($publicId, $identity, $sinceVersion),
                ]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', $resource === 'actions'
                    ? 'That method is not supported for Hearthmere actions.'
                    : 'That method is not supported for Hearthmere invitation links.');
            }
            $body = $request->json();
            if ($resource === 'actions') {
                $type = $body['type'] ?? null;
                $expectedVersion = $body['expected_version'] ?? null;
                if (!is_string($type) || trim($type) === '') {
                    throw new ApiException(422, 'validation_failed', 'type must name a Hearthmere action.');
                }
                if (!is_int($expectedVersion) || $expectedVersion < 0) {
                    throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->hearthmere->submitAction($publicId, $body, $identity),
                ]), $identity);
            }

            $expiresIn = $body['expires_in_seconds'] ?? null;
            if ($expiresIn !== null && (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > 2_592_000)) {
                throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->hearthmere->createLink($publicId, $body, $identity),
            ], 201), $identity);
        }

        return null;
    }

    private function dispatchMahjong(Request $request): ?Response
    {
        if ($request->path === '/v1/mahjong/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $games = $this->mahjong->listGamesForIdentity($identity, $limit, $offset);
                return $this->withChessIdentity(Response::json([
                    'data' => $games,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'offset' => max(0, $offset),
                        'count' => count($games),
                    ],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->mahjong->createGame($request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Mahjong games.');
        }

        if ($request->path === '/v1/mahjong/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->mahjong->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the Mahjong profile.');
        }

        if ($request->path === '/v1/mahjong/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Mahjong invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->mahjong->claimLink($token, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/mahjong/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for Mahjong rejoins.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            $gameId = $body['game_id'] ?? null;
            if ($gameId !== null
                && (!is_string($gameId)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $gameId) !== 1)) {
                throw new ApiException(422, 'validation_failed', 'game_id must be a Mahjong game id.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->mahjong->rejoinSeat($token, $identity, $gameId),
            ]), $identity);
        }

        if (preg_match('#^/v1/mahjong/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(actions|links))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $resource = $matches[2] ?? '';
            if ($resource === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this Mahjong game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->mahjong->findGame($publicId, $identity, $sinceVersion),
                ]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', $resource === 'actions'
                    ? 'That method is not supported for Mahjong actions.'
                    : 'That method is not supported for Mahjong invitation links.');
            }
            if ($resource === 'actions') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->mahjong->submitAction($publicId, $request->json(), $identity),
                ]), $identity);
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->mahjong->createLink($publicId, $identity),
            ], 201), $identity);
        }

        return null;
    }

    private function dispatchBackgammon(Request $request): ?Response
    {
        if ($request->path === '/v1/backgammon/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $games = $this->backgammon->listGamesForIdentity($identity, $limit, $offset);
                return $this->withChessIdentity(Response::json([
                    'data' => $games,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'offset' => max(0, $offset),
                        'count' => count($games),
                    ],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                $body = $request->json();
                if (isset($body['creator_color'])
                    && (!is_string($body['creator_color'])
                        || !in_array(strtolower(trim($body['creator_color'])), ['white', 'black', 'random'], true))) {
                    throw new ApiException(422, 'validation_failed', 'creator_color must be white, black or random.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->backgammon->createGame($body, $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for backgammon games.');
        }

        if ($request->path === '/v1/backgammon/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->backgammon->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the backgammon profile.');
        }

        if ($request->path === '/v1/backgammon/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for backgammon invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->backgammon->claimLink($token, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/backgammon/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for backgammon rejoins.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            $gameId = $body['game_id'] ?? null;
            if ($gameId !== null
                && (!is_string($gameId)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $gameId) !== 1)) {
                throw new ApiException(422, 'validation_failed', 'game_id must be a backgammon game id.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->backgammon->rejoinSeat($token, $identity, $gameId),
            ]), $identity);
        }

        if (preg_match('#^/v1/backgammon/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(actions|links))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $resource = $matches[2] ?? '';
            if ($resource === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this backgammon game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->backgammon->findGame($publicId, $identity, $sinceVersion),
                ]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', $resource === 'actions'
                    ? 'That method is not supported for backgammon actions.'
                    : 'That method is not supported for backgammon invitation links.');
            }
            if ($resource === 'actions') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->backgammon->submitAction($publicId, $request->json(), $identity),
                ]), $identity);
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->backgammon->createLink($publicId, $identity),
            ], 201), $identity);
        }

        return null;
    }

    private function dispatchCheckers(Request $request): ?Response
    {
        if ($request->path === '/v1/checkers/games') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $games = $this->checkers->listGamesForIdentity($identity, $limit, $offset);
                return $this->withChessIdentity(Response::json([
                    'data' => $games,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'offset' => max(0, $offset),
                        'count' => count($games),
                    ],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                $body = $request->json();
                if (isset($body['creator_color'])
                    && (!is_string($body['creator_color'])
                        || !in_array(strtolower(trim($body['creator_color'])), ['black', 'red', 'random'], true))) {
                    throw new ApiException(422, 'validation_failed', 'creator_color must be black, red or random.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->checkers->createGame($body, $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers games.');
        }

        if ($request->path === '/v1/checkers/profile') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            if ($request->method === 'PATCH') {
                $body = $request->json();
                $displayName = $body['display_name'] ?? null;
                if (!is_string($displayName)) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }
                $displayName = trim($displayName);
                if ($displayName === '' || mb_strlen($displayName) > 40) {
                    throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
                }

                $identity['guest_profile'] = $this->chessGuests->updateDisplayName(
                    (string) $identity['guest_profile']['id'],
                    $displayName,
                );
                $this->checkers->updateGuestProfileSeatDisplayName(
                    (string) $identity['guest_profile']['id'],
                    (string) $identity['guest_profile']['display_name'],
                );
                return $this->withChessIdentity(Response::json([
                    'data' => $identity['guest_profile'],
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the checkers profile.');
        }

        if ($request->path === '/v1/checkers/links/claim') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers invitation claims.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->checkers->claimLink($token, $identity),
            ]), $identity);
        }

        if ($request->path === '/v1/checkers/rejoin') {
            $identity = $this->resolveChessIdentity($request);
            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers rejoins.');
            }
            $body = $request->json();
            $token = $body['token'] ?? null;
            if (!is_string($token) || trim($token) === '') {
                throw new ApiException(422, 'validation_failed', 'token must be a non-empty string.');
            }
            $gameId = $body['game_id'] ?? null;
            if ($gameId !== null
                && (!is_string($gameId)
                    || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $gameId) !== 1)) {
                throw new ApiException(422, 'validation_failed', 'game_id must be a checkers game id.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->checkers->rejoinSeat($token, $identity, $gameId),
            ]), $identity);
        }

        if (preg_match('#^/v1/checkers/games/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})(?:/(moves|resign|takeback|links))?$#i', $request->path, $matches)) {
            $identity = $this->resolveChessIdentity($request);
            $publicId = $matches[1];
            $action = $matches[2] ?? '';

            if ($action === '') {
                if ($request->method !== 'GET') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this checkers game.');
                }
                $sinceVersion = null;
                if (isset($request->query['since_version'])) {
                    $sinceVersion = filter_var($request->query['since_version'], FILTER_VALIDATE_INT, [
                        'options' => ['min_range' => 0],
                    ]);
                    if ($sinceVersion === false) {
                        throw new ApiException(422, 'validation_failed', 'since_version must be a nonnegative integer.');
                    }
                }
                $game = $this->checkers->findGame($publicId, $identity, $sinceVersion);
                return $this->withChessIdentity(Response::json(['data' => $game]), $identity);
            }

            if ($action === 'moves') {
                if ($request->method !== 'POST') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers moves.');
                }
                $body = $request->json();
                $path = $body['path'] ?? null;
                if (!is_array($path) || !array_is_list($path)) {
                    throw new ApiException(422, 'validation_failed', 'path must be a list of board square strings.');
                }
                foreach ($path as $square) {
                    if (!is_string($square)) {
                        throw new ApiException(422, 'validation_failed', 'path must be a list of board square strings.');
                    }
                }
                $expectedVersion = $body['expected_version'] ?? null;
                if ($expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
                    throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
                }
                $game = $this->checkers->submitMove($publicId, [
                    'path' => $path,
                    'expected_version' => $expectedVersion,
                ], $identity);
                return $this->withChessIdentity(Response::json(['data' => $game]), $identity);
            }

            if ($action === 'resign') {
                if ($request->method !== 'POST') {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers resignations.');
                }
                return $this->withChessIdentity(Response::json([
                    'data' => $this->checkers->resign($publicId, $identity),
                ]), $identity);
            }

            if ($action === 'takeback') {
                if ($request->method === 'POST') {
                    $game = $this->checkers->requestTakeback($publicId, $identity);
                } elseif ($request->method === 'DELETE') {
                    $game = $this->checkers->cancelTakeback($publicId, $identity);
                } else {
                    throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers takebacks.');
                }
                return $this->withChessIdentity(Response::json(['data' => $game]), $identity);
            }

            if ($request->method !== 'POST') {
                throw new ApiException(405, 'method_not_allowed', 'That method is not supported for checkers invitation links.');
            }
            $body = $request->json();
            $type = $body['type'] ?? null;
            if (!is_string($type) || !in_array(strtolower(trim($type)), ['play', 'spectate'], true)) {
                throw new ApiException(422, 'validation_failed', 'type must be play or spectate.');
            }
            $expiresIn = $body['expires_in_seconds'] ?? null;
            if ($expiresIn !== null && (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > 2_592_000)) {
                throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
            }
            return $this->withChessIdentity(Response::json([
                'data' => $this->checkers->createLink($publicId, $body, $identity),
            ], 201), $identity);
        }

        return null;
    }

    private function dispatchTrivia(Request $request): ?Response
    {
        if ($request->path === '/v1/trivia/rooms') {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'GET') {
                $limit = isset($request->query['limit']) ? (int) $request->query['limit'] : 100;
                $offset = isset($request->query['offset']) ? (int) $request->query['offset'] : 0;
                $rooms = $this->trivia->listRoomsForIdentity($identity, $limit, $offset);
                return $this->withChessIdentity(Response::json([
                    'data' => $rooms,
                    'meta' => [
                        'limit' => max(1, min(100, $limit)),
                        'offset' => max(0, $offset),
                        'count' => count($rooms),
                    ],
                ]), $identity);
            }
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->createRoom($request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for trivia rooms.');
        }

        if ($request->method === 'POST' && $request->path === '/v1/trivia/links/claim') {
            $identity = $this->resolveTriviaIdentity($request);
            $body = $request->json();
            return $this->withChessIdentity(Response::json([
                'data' => $this->trivia->claimLink((string) ($body['token'] ?? ''), $identity),
            ]), $identity);
        }
        if ($request->method === 'POST' && preg_match('#^/v1/trivia/links/([A-Za-z0-9_-]+)/claim$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            return $this->withChessIdentity(Response::json([
                'data' => $this->trivia->claimLink($matches[1], $identity),
            ]), $identity);
        }
        if ($request->method === 'POST' && $request->path === '/v1/trivia/rejoin') {
            $identity = $this->resolveTriviaIdentity($request);
            $body = $request->json();
            return $this->withChessIdentity(Response::json([
                'data' => $this->trivia->rejoinPlayer(
                    (string) ($body['token'] ?? ''),
                    $identity,
                    isset($body['room_id']) ? (string) $body['room_id'] : null,
                ),
            ]), $identity);
        }
        if ($request->method === 'POST' && preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})/rejoin$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            $body = $request->json();
            return $this->withChessIdentity(Response::json([
                'data' => $this->trivia->rejoinPlayer((string) ($body['token'] ?? ''), $identity, $matches[1]),
            ]), $identity);
        }

        if (preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})/replay$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->replayRoom($matches[1], $request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for trivia room replays.');
        }

        if (preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'GET') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->findRoom($matches[1], $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this trivia room.');
        }

        if (preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})/links$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->createLink($matches[1], $request->json(), $identity),
                ], 201), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for trivia invitation links.');
        }

        if (preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})/start$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->startRoom($matches[1], $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for trivia room starts.');
        }

        if (preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})/rounds/advance$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->advanceRound($matches[1], $request->json(), $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for trivia rounds.');
        }

        if (preg_match('#^/v1/trivia/rooms/([A-Fa-f0-9-]{36})/answers$#', $request->path, $matches)) {
            $identity = $this->resolveTriviaIdentity($request);
            if ($request->method === 'POST') {
                return $this->withChessIdentity(Response::json([
                    'data' => $this->trivia->submitAnswer($matches[1], $request->json(), $identity),
                ]), $identity);
            }
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for trivia answers.');
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function optionalAuthenticatedUser(Request $request): ?array
    {
        if ($request->header('authorization') === null) {
            return null;
        }

        return $this->auth->authenticatedUser($request->bearerToken());
    }

    /** @return array<string, mixed> */
    private function resolveChessIdentity(Request $request): array
    {
        $identity = $this->chessGuests->resolve($this->optionalAuthenticatedUser($request));
        $headers = $identity['response_headers'] ?? [];
        $this->chessIdentityResponseHeaders = is_array($headers) ? $headers : [];

        return $identity;
    }

    /** @return array<string, mixed> */
    private function resolveTriviaIdentity(Request $request): array
    {
        $identity = $this->triviaGuests->resolve($this->optionalAuthenticatedUser($request));
        $headers = $identity['response_headers'] ?? [];
        $this->chessIdentityResponseHeaders = is_array($headers) ? $headers : [];

        return $identity;
    }

    /**
     * @param array<string, mixed> $identity
     */
    private function withChessIdentity(Response $response, array $identity): Response
    {
        $headers = $identity['response_headers'] ?? [];

        return is_array($headers) && $headers !== []
            ? $response->withHeaders($headers)
            : $response;
    }

    /** @return array{string, ?string, bool}|null */
    private function contentRoute(string $path): ?array
    {
        if (preg_match('#^/v1/magic/(decks|guides)(?:/([a-z0-9-]+))?$#', $path, $matches)) {
            return [$matches[1], $matches[2] ?? null, true];
        }
        if (preg_match('#^/v1/(recipes|decks|guides|games|music|videos|books)(?:/([a-z0-9-]+))?$#', $path, $matches)) {
            return [$matches[1], $matches[2] ?? null, true];
        }
        if (preg_match('#^/(recipes|decks|guides|games|music|videos|books)(?:/([a-z0-9-]+))?$#', $path, $matches)) {
            return [$matches[1], $matches[2] ?? null, false];
        }

        return null;
    }

    /**
     * Saved PoE 2 builds (shared contract poe2-builds-api). A build belongs to the logged-in
     * user when there is one, and to the guest cookie profile otherwise.
     */
    private function dispatchPoe2(Request $request): ?Response
    {
        if ($request->path === '/v1/poe2/tree') {
            return $this->poe2TreeResponse($request);
        }

        $isCollection = $request->path === '/v1/poe2/builds';
        $buildId = null;
        if (!$isCollection) {
            if (preg_match('#^/v1/poe2/builds/([A-Fa-f0-9-]{36})$#', $request->path, $matches) !== 1) {
                return null;
            }
            $buildId = $matches[1];
        }

        if (!in_array($request->method, $isCollection ? ['GET', 'POST'] : ['GET', 'PUT', 'DELETE'], true)) {
            throw new ApiException(405, 'method_not_allowed', $isCollection
                ? 'That method is not supported for PoE 2 builds.'
                : 'That method is not supported for this PoE 2 build.');
        }
        if ($request->method !== 'GET') {
            // Checked before the owner is resolved so a rejected request never touches data.
            $this->requireSiteWriteOrigin($request, 'PoE 2 build changes must come from this site or an allowed origin.');
        }

        $identity = $this->resolvePoe2Identity($request);
        $owner = $identity['owner'];

        if ($isCollection) {
            if ($request->method === 'GET') {
                $adoption = $this->adoptGuestPoe2Builds($owner);
                $builds = $this->poe2Builds->listForOwner($owner);
                return $this->withChessIdentity(Response::json([
                    'data' => $builds,
                    'meta' => [
                        'count' => count($builds),
                        'limit' => Poe2BuildRepository::MAX_BUILDS_PER_OWNER,
                        'owner' => $owner['type'],
                    ] + ($adoption === null ? [] : [
                        'adopted_from_guest' => $adoption['adopted'],
                        'guest_builds_remaining' => $adoption['remaining'],
                    ]),
                ]), $identity);
            }

            return $this->withChessIdentity(Response::json([
                'data' => $this->poe2Builds->create($owner, $this->poe2WriteInput($request)),
            ], 201), $identity);
        }

        if ($request->method === 'GET') {
            return $this->withChessIdentity(Response::json([
                'data' => $this->poe2Builds->find($owner, $buildId),
            ]), $identity);
        }
        if ($request->method === 'PUT') {
            return $this->withChessIdentity(Response::json([
                'data' => $this->poe2Builds->update($owner, $buildId, $this->poe2WriteInput($request)),
            ]), $identity);
        }

        $this->poe2Builds->delete($owner, $buildId);
        return $this->withChessIdentity(Response::empty(), $identity);
    }

    /**
     * The current imported passive tree (shared contract poe2-tree-model). Browsers revalidate
     * on every load and receive 304 while the imported version is unchanged.
     */
    private function poe2TreeResponse(Request $request): Response
    {
        if ($request->method !== 'GET') {
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for the PoE 2 passive tree.');
        }
        $version = $this->poe2Tree->current();
        if ($version === null) {
            throw new ApiException(503, 'poe2_tree_unavailable', 'The passive tree has not been imported yet.');
        }

        $etag = $this->poe2Tree->etag($version);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-cache'];
        // nginx weakens the ETag of a gzipped response, so compare weakly.
        foreach (explode(',', $request->header('if-none-match') ?? '') as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || preg_replace('#^W/#', '', $candidate) === $etag) {
                return Response::empty(304, $headers);
            }
        }

        return Response::json(['data' => $this->poe2Tree->payload($version)], 200, $headers);
    }

    /**
     * Body of a PoE 2 build write with structured fields kept at their wire-level types.
     *
     * Request::json() decodes JSON objects and JSON arrays to the same PHP array type, so a
     * numeric-key object such as {"0":"a"} is indistinguishable from the array ["a"]. The
     * body is decoded a second time without that collapse. Node lists and the nested inventory
     * are restored from it: arrays stay PHP lists while objects stay stdClass instances for the
     * repository to validate. Every other field, and every invalid_json outcome, still comes
     * from Request::json().
     *
     * @return array<string, mixed>
     */
    private function poe2WriteInput(Request $request): array
    {
        $input = $request->json();
        if ($input === []) {
            return $input;
        }

        // Request keeps the raw body private and exposes only the collapsed json() view.
        $rawBody = (new \ReflectionProperty(Request::class, 'rawBody'))->getValue($request);

        try {
            $wire = json_decode((string) $rawBody, false, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new ApiException(400, 'invalid_json', 'The request body must contain valid JSON.', [
                'reason' => $error->getMessage(),
            ]);
        }
        if (!$wire instanceof \stdClass) {
            throw new ApiException(400, 'invalid_json', 'The request body must be a JSON object.');
        }

        $wireFields = get_object_vars($wire);
        foreach (['allocated_node_ids', 'must_have_node_ids', 'considered_node_ids', 'inventory'] as $field) {
            if (array_key_exists($field, $wireFields)) {
                $input[$field] = $wireFields[$field];
            }
        }

        return $input;
    }

    /**
     * Resolves who owns the PoE 2 builds for this request. A logged-in user (Bearer token or
     * site login session) never mints a guest profile; everyone else is the guest cookie profile.
     *
     * @return array{owner: array{type: string, id: string}, response_headers: array<string, string>}
     */
    /**
     * Builds saved as a guest follow the visitor into their account: the first build list after
     * signing in moves them off the guest cookie's profile. Null when there was nothing to move.
     *
     * @param array{type: string, id: string} $owner
     * @return array{adopted: int, remaining: int}|null
     */
    private function adoptGuestPoe2Builds(array $owner): ?array
    {
        if ($owner['type'] !== 'user') {
            return null;
        }
        $guestProfileId = $this->chessGuests->existingGuestProfileId();
        if ($guestProfileId === null) {
            return null;
        }
        $adoption = $this->poe2Builds->adoptGuestBuilds($guestProfileId, $owner['id']);

        return $adoption['adopted'] === 0 && $adoption['remaining'] === 0 ? null : $adoption;
    }

    private function resolvePoe2Identity(Request $request): array
    {
        // A malformed or invalid Authorization header still fails with 401 here.
        $user = $this->optionalAuthenticatedUser($request) ?? $this->siteSessionUser();
        if ($user !== null) {
            return [
                'owner' => ['type' => 'user', 'id' => (string) $user['id']],
                'response_headers' => [],
            ];
        }

        $identity = $this->chessGuests->resolve(null);
        $headers = $identity['response_headers'] ?? [];
        $headers = is_array($headers) ? $headers : [];
        // Stored on the application so the guest cookie also reaches error responses.
        $this->chessIdentityResponseHeaders = $headers;

        return [
            'owner' => ['type' => 'guest', 'id' => (string) $identity['guest_profile']['id']],
            'response_headers' => $headers,
        ];
    }

    /**
     * Reads the site login session without ever creating or writing one. The session is only
     * opened when its cookie was sent, and the lock is released as soon as it has been read.
     * Anything short of a confirmed active user returns null so the caller falls back to guest.
     */
    private function siteSessionUser(): ?array
    {
        if (session_status() === PHP_SESSION_DISABLED) {
            return null;
        }

        $sessionName = session_name();
        $sessionId = is_string($sessionName) && $sessionName !== '' ? ($_COOKIE[$sessionName] ?? null) : null;
        if (!is_string($sessionId) || preg_match('/\A[A-Za-z0-9,-]{1,256}\z/', $sessionId) !== 1) {
            return null;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (headers_sent() || !session_start(['read_and_close' => true])) {
                return null;
            }
        }

        $sessionUser = $_SESSION['admin_user'] ?? $_SESSION['user'] ?? null;
        $userId = is_array($sessionUser) ? ($sessionUser['id'] ?? null) : null;
        if (!is_string($userId)
            || preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $userId) !== 1
        ) {
            return null;
        }

        try {
            return $this->auth->userById($userId);
        } catch (ApiException) {
            return null;
        }
    }

    /**
     * A visitor's collectible collection: which figures they own. It is the signed-in account's,
     * or else the guest collection the long-lived wowie_collection cookie names. A guest gets the
     * cookie with their first saved figure, and every request renews it. The first read while
     * signed in merges that browser's guest collection into the account.
     */
    private function dispatchWeddingRegistry(Request $request): ?Response
    {
        $routes = [
            '/v1/wedding-registry/catalog' => 'GET',
            '/v1/wedding-registry/me' => 'GET',
            '/v1/wedding-registry/profile' => 'PUT',
            '/v1/wedding-registry/enrollments' => 'POST',
            '/v1/wedding-registry/picks' => 'POST',
        ];
        if (!isset($routes[$request->path])) {
            return null;
        }
        if ($request->method !== $routes[$request->path]) {
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this wedding registry route.');
        }
        if ($request->path === '/v1/wedding-registry/catalog') {
            return Response::json(['data' => ['registries' => WeddingRegistryCatalog::registries()]]);
        }
        if ($request->method !== 'GET') {
            // Checked before the user is resolved so a rejected request never touches data.
            $this->requireSiteWriteOrigin($request, 'Wedding registry changes must come from this site or an allowed origin.');
        }

        $userId = (string) $this->auth->authenticatedUser($request->bearerToken())['id'];

        return match ($request->path) {
            '/v1/wedding-registry/me' => Response::json(['data' => [
                'profile' => $this->weddingRegistry->profile($userId),
                'enrollments' => $this->weddingRegistry->enrollments($userId),
                'picks' => $this->weddingRegistry->picks($userId),
            ]]),
            '/v1/wedding-registry/profile' => Response::json([
                'data' => $this->weddingRegistry->saveProfile($userId, $request->json()),
            ]),
            '/v1/wedding-registry/enrollments' => Response::json(['data' => [
                'enrollments' => $this->weddingRegistry->enroll($userId, $this->weddingRegistryList($request->json(), 'registries', true)),
            ]]),
            '/v1/wedding-registry/picks' => Response::json(['data' => [
                'picks' => $this->weddingRegistry->savePicks($userId, $this->weddingRegistryList($request->json(), 'picks', false)),
            ]]),
        };
    }

    /**
     * Reads a list field from a wedding registry request body; the repository validates its items.
     *
     * @param array<string, mixed> $body
     * @return array<mixed>
     */
    private function weddingRegistryList(array $body, string $field, bool $optional): array
    {
        $value = $body[$field] ?? null;
        if ($value === null && $optional) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(422, 'validation_failed', "The {$field} field must be a list.", [
                'fields' => [$field => 'Provide a list.'],
            ]);
        }

        return $value;
    }

    private function dispatchCollection(Request $request): ?Response
    {
        $routes = [
            '/v1/collectibles/collection' => 'GET',
            '/v1/collectibles/collection/figures' => 'PUT',
            '/v1/collectibles/collection/merge' => 'POST',
        ];
        if (!isset($routes[$request->path])) {
            return null;
        }
        if ($request->method !== $routes[$request->path]) {
            throw new ApiException(405, 'method_not_allowed', 'That method is not supported for this collection route.');
        }
        $writing = $request->method !== 'GET';
        if ($writing) {
            // Checked before the owner is resolved so a rejected request never touches data.
            $this->requireSiteWriteOrigin($request, 'Collection changes must come from this site or an allowed origin.');
        }

        // Validated before any guest collection is created for it.
        $figure = $request->path === '/v1/collectibles/collection/figures'
            ? CollectibleCollectionRepository::validFigure($request->json())
            : null;
        $mergeFigures = $request->path === '/v1/collectibles/collection/merge'
            ? CollectibleCollectionRepository::validMergeFigures($request->json()['figures'] ?? null)
            : null;

        // A malformed or invalid Authorization header still fails with 401 here.
        $user = $this->optionalAuthenticatedUser($request) ?? $this->siteSessionUser();
        $secure = $this->isSecureRequest($request);
        $token = $this->collection->cookieToken();
        $guestId = $token === null ? null : $this->collection->findGuest($token);
        $adopted = null;
        if ($user !== null) {
            $owner = ['type' => 'user', 'id' => (string) $user['id']];
            if ($guestId !== null && !$writing) {
                $adopted = $this->collection->adoptGuest($guestId, $owner['id']);
                $this->chessIdentityResponseHeaders = ['Set-Cookie' => CollectibleCollectionRepository::expiredCookieHeader($secure)];
            }
        } elseif ($guestId !== null) {
            $owner = ['type' => 'guest', 'id' => $guestId];
            $this->chessIdentityResponseHeaders = ['Set-Cookie' => CollectibleCollectionRepository::cookieHeader((string) $token, $secure)];
        } elseif ($writing) {
            $guest = $this->collection->createGuest();
            $owner = ['type' => 'guest', 'id' => $guest['id']];
            $this->chessIdentityResponseHeaders = ['Set-Cookie' => CollectibleCollectionRepository::cookieHeader($guest['token'], $secure)];
        } else {
            $owner = null;
        }
        $ownerName = $owner !== null && $owner['type'] === 'user' ? 'account' : 'guest';

        if ($figure !== null) {
            return Response::json([
                'data' => $this->collection->setFigure($owner, $figure),
                'meta' => ['owner' => $ownerName],
            ]);
        }

        $merged = $mergeFigures === null ? null : $this->collection->mergeFigures($owner, $mergeFigures);
        $figures = $owner === null ? [] : $this->collection->figures($owner);

        return Response::json([
            'data' => $figures,
            'meta' => ['owner' => $ownerName, 'count' => count($figures)]
                + ($merged === null ? [] : ['merged' => $merged])
                + ($adopted === null ? [] : ['merged_from_guest' => $adopted]),
        ]);
    }

    private function isSecureRequest(Request $request): bool
    {
        $forwardedProto = strtolower(trim(explode(',', $request->header('x-forwarded-proto') ?? '')[0]));

        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';
    }

    /**
     * Writes authorised by cookies (PoE 2 builds, collections) need a browser-sent Origin that is
     * this site itself or one from the same WOWIE_CORS_ORIGINS allow-list that corsHeaders() uses.
     */
    private function requireSiteWriteOrigin(Request $request, string $message): void
    {
        $origin = $request->header('origin');
        if ($origin === null) {
            return;
        }

        $origin = trim($origin);
        $allowed = $this->config->csv('WOWIE_CORS_ORIGINS', [
            'https://wowiekowie.com',
            'https://www.wowiekowie.com',
        ]);
        if (in_array($origin, $allowed, true)) {
            return;
        }

        $host = trim($request->header('host') ?? '');
        if ($host !== '') {
            $forwardedProto = strtolower(trim(explode(',', $request->header('x-forwarded-proto') ?? '')[0]));
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';
            if (strtolower($origin) === strtolower(($isHttps ? 'https' : 'http') . '://' . $host)) {
                return;
            }
        }

        throw new ApiException(403, 'origin_not_allowed', $message);
    }

    private function isCookieAuthMode(Request $request): bool
    {
        return strtolower(trim($request->header(self::AUTH_MODE_HEADER) ?? '')) === 'cookie';
    }

    /**
     * Public browser sessions (shared contract public-browser-auth): the refresh token
     * travels only in the host-only HttpOnly wowie_refresh cookie, never in JSON.
     */
    private function dispatchBrowserAuth(Request $request): Response
    {
        $this->requireTrustedBrowserOrigin($request);

        $ip = $request->remoteAddress;
        $userAgent = $request->header('user-agent');

        if ($request->path === '/v1/auth/register') {
            return $this->browserSessionResponse($this->auth->register($request->json(), $ip, $userAgent), 201);
        }
        if ($request->path === '/v1/auth/login') {
            return $this->browserSessionResponse($this->auth->login($request->json(), $ip, $userAgent), 200);
        }
        if ($request->path === '/v1/auth/refresh') {
            try {
                $payload = $this->auth->refresh($this->refreshCookie($request), $ip, $userAgent);
            } catch (ApiException $error) {
                // Terminal authentication failures (missing, invalid, expired, revoked,
                // reused token or inactive account) clear the browser cookie. Transient
                // server failures leave it untouched and surface as errors.
                if ($error->status === 401 || $error->status === 403) {
                    $this->authResponseHeaders = ['Set-Cookie' => [$this->expiredRefreshCookie(), ArcadeAccess::expire()]];
                }
                throw $error;
            }

            return $this->browserSessionResponse($payload, 200);
        }

        // POST /v1/auth/logout: revoke first; only expire the cookie once revocation succeeded.
        $this->auth->logout($this->refreshCookie($request));

        return Response::empty(204, [
            'Set-Cookie' => [$this->expiredRefreshCookie(), ArcadeAccess::expire()],
            'Cache-Control' => 'no-store',
        ]);
    }

    private function requireTrustedBrowserOrigin(Request $request): void
    {
        $origin = trim($request->header('origin') ?? '');
        // Cookie mode is opt-in: only origins explicitly listed in WOWIE_CORS_ORIGINS qualify.
        $allowed = $this->config->csv('WOWIE_CORS_ORIGINS');
        if ($origin === '' || strtolower($origin) === 'null' || !in_array($origin, $allowed, true)) {
            throw new ApiException(403, 'origin_not_allowed', 'Browser session requests must come from an allowed origin.');
        }
    }

    private function browserSessionResponse(array $payload, int $status): Response
    {
        $refreshToken = (string) ($payload['refresh_token'] ?? '');
        $lifetime = max(0, (int) ($payload['refresh_expires_in'] ?? 0));
        unset($payload['refresh_token']);
        if ($refreshToken === '' || $lifetime === 0) {
            throw new \RuntimeException('Browser session could not be established: refresh credential missing.');
        }
        $payload['user'] = $this->browserSessionUser($payload['user'] ?? null);

        return Response::json($payload, $status, [
            'Set-Cookie' => [
                $this->refreshCookieHeader($refreshToken, $lifetime),
                ArcadeAccess::issue($this->pdo, $this->config, $refreshToken, $lifetime),
            ],
        ]);
    }

    /**
     * Normalizes the cookie-mode user to the public-browser-auth shape:
     * id, email, display_name, roles, status, email_verified_at, created_at.
     */
    private function browserSessionUser(mixed $user): array
    {
        if (!is_array($user) || (string) ($user['id'] ?? '') === '') {
            throw new \RuntimeException('Browser session could not be established: user record missing.');
        }

        $statement = $this->pdo->prepare('SELECT email_verified_at FROM users WHERE id = :id');
        $statement->execute(['id' => (string) $user['id']]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !array_key_exists('email_verified_at', $row)) {
            throw new \RuntimeException('Browser session could not be established: user record could not be loaded.');
        }
        $verifiedAt = $row['email_verified_at'];

        $roles = $user['roles'] ?? [];

        return [
            'id' => (string) $user['id'],
            'email' => (string) ($user['email'] ?? ''),
            'display_name' => (string) ($user['display_name'] ?? ''),
            'roles' => is_array($roles) ? array_values(array_map('strval', $roles)) : [],
            'status' => (string) ($user['status'] ?? ''),
            'email_verified_at' => $verifiedAt === null ? null : (string) $verifiedAt,
            'created_at' => (string) ($user['created_at'] ?? ''),
        ];
    }

    private function refreshCookie(Request $request): string
    {
        $cookieHeader = $request->header('cookie') ?? '';
        foreach (explode(';', $cookieHeader) as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) !== 2 || trim($parts[0]) !== self::REFRESH_COOKIE_NAME) {
                continue;
            }
            $value = trim($parts[1]);

            return preg_match('/^[A-Za-z0-9_-]{1,512}$/', $value) === 1 ? $value : '';
        }

        return '';
    }

    private function refreshCookieHeader(string $token, int $lifetime): string
    {
        return sprintf(
            '%s=%s; Max-Age=%d; Expires=%s; Path=%s; HttpOnly; Secure; SameSite=Lax',
            self::REFRESH_COOKIE_NAME,
            $token,
            $lifetime,
            gmdate('D, d M Y H:i:s \G\M\T', time() + $lifetime),
            self::REFRESH_COOKIE_PATH,
        );
    }

    private function expiredRefreshCookie(): string
    {
        return sprintf(
            '%s=; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Path=%s; HttpOnly; Secure; SameSite=Lax',
            self::REFRESH_COOKIE_NAME,
            self::REFRESH_COOKIE_PATH,
        );
    }

    /** @return array<string, string> */
    private function corsHeaders(Request $request): array
    {
        $origin = $request->header('origin');
        $allowed = $this->config->csv('WOWIE_CORS_ORIGINS', [
            'https://wowiekowie.com',
            'https://www.wowiekowie.com',
        ]);
        if ($origin === null || !in_array($origin, $allowed, true)) {
            return [];
        }

        return [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, X-Request-ID',
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ];
    }
}
