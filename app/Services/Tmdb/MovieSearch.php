<?php

namespace App\Services\Tmdb;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Recherche de films sur TMDB selon le mode choisi (titre, réalisateur, acteur ou studio) :
 * requête à l'API et mise en forme des résultats TMDB au format interne (normalize()). Les détails
 * par film ne sont chargés que pour les recherches combinées qui en ont besoin pour leurs filtres.
 */
class MovieSearch
{
    public function __construct(private TmdbConnector $connector) {}

    /**
     * @return array{results: array<int, array<string, mixed>>, total_pages: int, total_results: int, error: ?string}
     */
    public function search(string $query, string $mode = 'title', ?int $minYear = null, bool $enrichDetails = false, int $page = 1): array
    {
        if (! $this->connector->configured()) {
            return ['results' => [], 'total_pages' => 1, 'total_results' => 0, 'error' => 'La clé TMDB est absente de la configuration.'];
        }
        if (blank(trim($query))) {
            return ['results' => [], 'total_pages' => 1, 'total_results' => 0, 'error' => null];
        }

        // À incrémenter quand la forme ou la logique des résultats mis en cache change, pour
        // ne jamais resservir une entrée périmée issue d'une version précédente de la méthode.
        $cacheVersion = 'v9';
        $remotePage = match (true) {
            $mode === 'studio' && ! $enrichDetails => max(1, $page),
            $mode === 'title' && ! $enrichDetails && ! $minYear => max(1, $page),
            default => 1,
        };
        $cacheKey = 'tmdb.search.'.$cacheVersion.'.'.$mode.'.'.md5(strtolower(trim($query))).'.y'.($minYear ?? 'all').'.'.($enrichDetails ? 'details' : 'basic').'.p'.$remotePage;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $metadata = ['total_pages' => 1, 'total_results' => 0];

            if ($mode === 'studio') {
                $studioResult = $this->byStudio($query, $minYear, $remotePage, $enrichDetails);
                if (isset($studioResult['error'])) {
                    return ['results' => [], ...$metadata, 'error' => $studioResult['error']];
                }

                $movies = $studioResult['movies'];
                $metadata = [
                    'total_pages' => $studioResult['total_pages'],
                    'total_results' => $studioResult['total_results'],
                ];
            } elseif ($mode === 'title') {
                $titleResult = $this->byTitle($query, $remotePage);
                if (isset($titleResult['error'])) {
                    return ['results' => [], ...$metadata, 'error' => $titleResult['error']];
                }

                $movies = $titleResult['movies'];
                $metadata = [
                    'total_pages' => $titleResult['total_pages'],
                    'total_results' => $titleResult['total_results'],
                ];
            } else {
                $movies = $this->byPerson($query, $mode);
                if (is_array($movies)) {
                    return ['results' => [], ...$metadata, 'error' => $movies['error'] ?? null];
                }
            }

            $movies = $this->normalize($movies);

            // Applique le filtre sur l'année minimale
            if ($minYear) {
                $movies = $movies->filter(fn ($m) => $m['year'] !== null && $m['year'] >= $minYear);
            }

            // Tri par année décroissante, valeurs nulles en fin de liste. Pas de plafond
            // arbitraire ici : en mode 'title' TMDB limite déjà à ~20 résultats par page, mais une
            // recherche par acteur/réalisateur doit pouvoir renvoyer une filmographie complète.
            $movies = $movies->sortByDesc(fn ($m) => $m['year'] ?? -9999)->values();

            $results = $movies->all();
            if ($enrichDetails) {
                $results = $this->withEnrichedDetails($results);
            }

            if (($mode !== 'studio' && $mode !== 'title') || $enrichDetails || ($mode === 'title' && $minYear)) {
                $metadata = ['total_pages' => max(1, (int) ceil(count($results) / 18)), 'total_results' => count($results)];
            }

            $response = [
                'results' => $results,
                ...$metadata,
                'error' => empty($results) && $metadata['total_results'] === 0 ? 'Aucun résultat.' : null,
            ];
            Cache::put($cacheKey, $response, now()->addHours(6));

            return $response;
        } catch (\Exception $e) {
            Log::warning('TMDB search failed.', ['message' => $e->getMessage()]);
            return ['results' => [], 'total_pages' => 1, 'total_results' => 0, 'error' => 'Erreur de connexion à TMDB.'];
        }
    }

    /**
     * @return array{movies: Collection, total_pages: int, total_results: int}|array{error: string}
     */
    private function byTitle(string $query, int $page): array
    {
        $response = $this->connector->client()->get('search/movie', $this->connector->withAuth([
            'query' => trim($query),
            'language' => 'fr-FR',
            'page' => $page,
        ]));

        if ($response->failed()) {
            Log::warning('TMDB search failed.', ['status' => $response->status(), 'body' => $response->body()]);
            return ['error' => 'Erreur TMDB.'];
        }

        return [
            'movies' => collect($response->json('results', [])),
            'total_pages' => max(1, (int) $response->json('total_pages', 1)),
            'total_results' => max(0, (int) $response->json('total_results', 0)),
        ];
    }

    /**
     * @return array{movies: Collection, total_pages: int, total_results: int}|array{error: string}
     */
    private function byStudio(string $query, ?int $minYear, int $requestedPage, bool $loadAllPages): array
    {
        $companyCacheKey = 'tmdb.company.search.v1.'.md5(mb_strtolower(trim($query)));
        $companyId = Cache::get($companyCacheKey);
        if (! $companyId) {
            $companyResponse = $this->connector->client()->get('search/company', $this->connector->withAuth([
                'query' => trim($query),
                'page' => 1,
            ]));

            if ($companyResponse->failed() || empty($companyResponse->json('results'))) {
                return ['error' => 'Studio non trouvé.'];
            }

            $companyId = $companyResponse->json('results.0.id');
            Cache::put($companyCacheKey, $companyId, now()->addHours(6));
        }

        $discoverParams = [
            'language' => 'fr-FR',
            'with_companies' => $companyId,
            'sort_by' => 'primary_release_date.desc',
        ];
        if ($minYear) {
            $discoverParams['primary_release_date.gte'] = $minYear.'-01-01';
        }

        // La page 1 sert aussi de métadonnée de pagination et reste en cache pour les pages
        // suivantes. Une recherche simple n'attend plus le chargement de toutes les pages.
        $firstPageCacheKey = 'tmdb.studio.discover.v1.'.md5(serialize($discoverParams)).'.p1';
        $firstData = Cache::get($firstPageCacheKey);
        if (! is_array($firstData)) {
            $firstPage = $this->connector->client()->get('discover/movie', $this->connector->withAuth([
                ...$discoverParams,
                'page' => 1,
            ]));

            if ($firstPage->failed()) {
                Log::warning('TMDB studio discover failed.', ['status' => $firstPage->status(), 'body' => $firstPage->body()]);
                return ['error' => 'Erreur TMDB.'];
            }

            $firstData = $firstPage->json();
            Cache::put($firstPageCacheKey, $firstData, now()->addHours(6));
        }

        // Conserve le plafond précédent de dix pages pour les recherches combinées.
        $maxPages = 10;
        $totalPages = max(1, min($firstData['total_pages'] ?? 1, $maxPages));
        $requestedPage = min(max(1, $requestedPage), $totalPages);
        $movies = collect($firstData['results'] ?? []);

        if ($requestedPage > 1) {
            $pageResponse = $this->connector->client()->get('discover/movie', $this->connector->withAuth([
                ...$discoverParams,
                'page' => $requestedPage,
            ]));
            if ($pageResponse->failed()) {
                Log::warning('TMDB studio discover page failed.', ['page' => $requestedPage, 'status' => $pageResponse->status()]);
                return ['error' => 'Erreur TMDB.'];
            }
            $movies = collect($pageResponse->json('results', []));
        } elseif ($loadAllPages && $totalPages > 1) {
            $extraPages = range(2, $totalPages);
            $poolResponses = Http::pool(function (Pool $pool) use ($extraPages, $discoverParams) {
                return collect($extraPages)->map(
                    fn ($page) => $this->connector->authorize($pool->as($page)->acceptJson())
                        ->get($this->connector->baseUrl().'discover/movie', $this->connector->withAuth([
                            ...$discoverParams,
                            'page' => $page,
                        ]))
                )->all();
            });

            foreach ($extraPages as $page) {
                $res = $poolResponses[$page] ?? null;
                if ($res instanceof Response && $res->ok()) {
                    $movies = $movies->merge($res->json('results') ?? []);
                }
            }
        }

        $totalResults = (int) ($firstData['total_results'] ?? $movies->count());

        return [
            'movies' => $movies,
            'total_pages' => $totalPages,
            'total_results' => min($totalResults, $totalPages * 20),
        ];
    }

    /**
     * @return Collection|array{results: array, error: ?string}
     */
    private function byPerson(string $query, string $mode): Collection|array
    {
        $personResponse = $this->connector->client()->get('search/person', $this->connector->withAuth([
            'query' => trim($query),
            'language' => 'fr-FR',
            'page' => 1,
        ]));

        if ($personResponse->failed() || empty($personResponse->json('results'))) {
            return ['results' => [], 'error' => 'Personne non trouvée.'];
        }

        $personId = $personResponse->json('results.0.id');

        $creditsResponse = $this->connector->client()->get("person/{$personId}/movie_credits", $this->connector->withAuth([
            'language' => 'fr-FR',
        ]));

        if ($creditsResponse->failed()) {
            return ['results' => [], 'error' => 'Erreur lors de la récupération des films.'];
        }

        $moviesKey = $mode === 'director' ? 'crew' : 'cast';
        $movies = collect($creditsResponse->json($moviesKey, []));

        if ($mode === 'director') {
            $movies = $movies->filter(fn ($m) => ($m['job'] ?? '') === 'Director');
        }

        return $movies;
    }

    /** Uniformise le format de base d'un lot de résultats bruts TMDB et écarte les entrées invalides. */
    private function normalize(Collection $movies): Collection
    {
        return $movies->map(function ($movie) {
            if (empty($movie['id']) || empty($movie['title'])) return null;
            $year = isset($movie['release_date']) && $movie['release_date'] ? (int) substr($movie['release_date'], 0, 4) : null;
            $character = strtolower((string) ($movie['character'] ?? ''));
            $genreIds = is_array($movie['genre_ids'] ?? null) ? $movie['genre_ids'] : [];

            return [
                'tmdb_id' => (string) $movie['id'],
                'title' => $movie['title'],
                'year' => $year,
                'release_date' => $movie['release_date'] ?? null,
                // Les cartes de recherche sont petites ; la fiche récupère une affiche w500 via find().
                'poster_url' => isset($movie['poster_path']) ? 'https://image.tmdb.org/t/p/w185'.$movie['poster_path'] : null,
                'type' => 'movie',
                'plot' => $movie['overview'] ?? null,
                'tmdb_rating' => !empty($movie['vote_average']) ? round($movie['vote_average'], 1) : null,
                // TMDB n'a pas d'indicateur propre pour les rôles de doublage. Beaucoup de
                // crédits voix le précisent directement ("Woody (voice)", "Narrator (voice)"),
                // mais de nombreuses fiches éditées par la communauté l'omettent — un crédit sur
                // un film classé Animation (genre id 16) est donc lui aussi traité comme du
                // doublage, puisqu'on ne peut pas apparaître à l'écran dans un film d'animation.
                'is_voice' => str_contains($character, 'voice')
                    || str_contains($character, 'narrat')
                    || collect($genreIds)->contains(fn ($genreId) => (int) $genreId === 16),
            ];
        })->filter()->unique('tmdb_id');
    }

    /**
     * Récupère les détails manquants (réalisateur, acteurs, studio) affichés sur les cartes. Mis en
     * cache par film (indépendamment du cache par requête ci-dessus, et bien plus longtemps puisque
     * le réalisateur/casting/studio d'un film ne changent jamais) : un film déjà croisé dans une
     * recherche passée — même sur une requête totalement différente — est servi instantanément au
     * lieu de rappeler TMDB. Seuls les vrais défauts de cache passent par le pool.
     *
     * @param  array<int, array<string, mixed>>  $results
     * @return array<int, array<string, mixed>>
     */
    private function withEnrichedDetails(array $results): array
    {
        if (count($results) === 0) {
            return $results;
        }

        $detailsCacheKey = fn (string $id) => 'tmdb.movie.details.v1.'.$id;

        $toFetch = [];
        foreach ($results as $i => $m) {
            $cachedDetails = Cache::get($detailsCacheKey($m['tmdb_id']));
            if ($cachedDetails !== null) {
                $results[$i] = [...$m, ...$cachedDetails];
            } else {
                $toFetch[] = $m;
            }
        }

        if (count($toFetch) === 0) {
            return $results;
        }

        $poolResponses = Http::pool(function (Pool $pool) use ($toFetch) {
            return collect($toFetch)->map(
                fn ($m) => $this->connector->authorize($pool->as($m['tmdb_id']))
                    ->get($this->connector->baseUrl()."movie/{$m['tmdb_id']}", $this->connector->withAuth([
                        'language' => 'fr-FR',
                        'append_to_response' => 'credits',
                    ]))
            )->all();
        });

        foreach ($results as &$movie) {
            $res = $poolResponses[$movie['tmdb_id']] ?? null;
            if ($res instanceof Response && $res->ok()) {
                $data = $res->json();
                $details = [
                    'director' => collect($data['credits']['crew'] ?? [])->firstWhere('job', 'Director')['name'] ?? null,
                    'actors' => collect($data['credits']['cast'] ?? [])->take(3)->pluck('name')->implode(', ') ?: null,
                    'studio' => collect($data['production_companies'] ?? [])->pluck('name')->implode(', ') ?: null,
                    'plot' => $data['overview'] ?: $movie['plot'],
                ];
                $movie = [...$movie, ...$details];
                Cache::put($detailsCacheKey($movie['tmdb_id']), $details, now()->addDays(7));
            }
        }
        unset($movie);

        return $results;
    }
}
