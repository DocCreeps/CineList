<?php

namespace App\Livewire\Search;

use App\Livewire\Concerns\InteractsWithMovies;
use App\Models\WatchlistItem;
use App\Services\TmdbClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    use InteractsWithMovies;

    #[Url]
    public string $queryTitle = '';

    #[Url]
    public string $queryDirector = '';

    #[Url]
    public string $queryActor = '';

    #[Url]
    public string $queryStudio = '';

    /** Champ réellement envoyé à TMDB ; les autres champs remplis affinent les résultats en local. */
    public string $searchMode = 'title';

    #[Url]
    public ?int $minYear = null;

    public bool $hasSearched = false;
    public ?string $searchError = null;

    #[Url]
    public string $roleFilter = 'all';
    public int $page = 1;
    public ?string $searchResultsCacheKey = null;
    public bool $paginateRemotePages = false;
    public int $remoteTotalPages = 1;
    public int $remoteTotalResults = 0;
    private const PER_PAGE = 18;

    public function mount(): void
    {
        // Les critères sont dans l'URL : relancer la recherche à l'arrivée permet de retrouver
        // ses résultats après un retour navigateur ou l'ouverture d'un lien partagé.
        $mode = $this->primaryMode();
        if ($mode !== null) {
            $this->searchMode = $mode;
            $this->performSearch();
        }
    }

    public function updatedQueryTitle(): void
    {
        $this->refreshSearch();
    }

    public function updatedQueryDirector(): void
    {
        $this->refreshSearch();
    }

    public function updatedQueryActor(): void
    {
        $this->refreshSearch();
    }

    public function updatedQueryStudio(): void
    {
        $this->refreshSearch();
    }

    public function updatedMinYear(): void
    {
        if ($this->hasSearched) {
            $this->performSearch();
        }
    }

    /**
     * Les quatre champs peuvent être remplis en même temps. L'un d'eux (par priorité : titre >
     * réalisateur > acteur > studio) pilote la requête TMDB ; les autres champs remplis sont
     * appliqués ensuite comme affinages locaux dans filteredResults(). Réévalué à chaque frappe,
     * pour que le champ qui pilote la requête puisse changer au fil de la saisie.
     */
    private function refreshSearch(): void
    {
        $this->roleFilter = 'all';
        $mode = $this->primaryMode();

        if ($mode === null) {
            $this->results = [];
            $this->discardSearchResultsCache();
            $this->hasSearched = false;
            $this->searchError = null;
            $this->searchMode = 'title';
            $this->page = 1;
            $this->paginateRemotePages = false;
            $this->remoteTotalPages = 1;
            $this->remoteTotalResults = 0;
            return;
        }

        $this->searchMode = $mode;
        $this->performSearch();
    }

    /** Retire un des champs de recherche sans effacer les autres critères. */
    public function removeQuery(string $field): void
    {
        abort_unless(in_array($field, ['title', 'director', 'actor', 'studio'], true), 422);

        match ($field) {
            'title' => $this->queryTitle = '',
            'director' => $this->queryDirector = '',
            'actor' => $this->queryActor = '',
            'studio' => $this->queryStudio = '',
        };

        $this->refreshSearch();
    }

    public function clearMinimumYear(): void
    {
        $this->minYear = null;
        if ($this->hasSearched) {
            $this->performSearch();
        }
    }

    public function clearRoleFilter(): void
    {
        $this->roleFilter = 'all';
        $this->page = 1;
        $this->syncVisibleResults();
    }

    private function primaryMode(): ?string
    {
        return match (true) {
            mb_strlen(trim($this->queryTitle)) >= 2 => 'title',
            mb_strlen(trim($this->queryDirector)) >= 2 => 'director',
            mb_strlen(trim($this->queryActor)) >= 2 => 'actor',
            mb_strlen(trim($this->queryStudio)) >= 2 => 'studio',
            default => null,
        };
    }

    public function currentQuery(): string
    {
        return match ($this->searchMode) {
            'director' => $this->queryDirector,
            'actor' => $this->queryActor,
            'studio' => $this->queryStudio,
            default => $this->queryTitle,
        };
    }

    /** Les champs non vides (2 caractères ou plus), pour l'affichage et pour piloter les filtres combinés. */
    public function activeQueries(): array
    {
        $entries = [];
        if (mb_strlen(trim($this->queryTitle)) >= 2) $entries['title'] = ['Titre', $this->queryTitle];
        if (mb_strlen(trim($this->queryDirector)) >= 2) $entries['director'] = ['Réalisateur', $this->queryDirector];
        if (mb_strlen(trim($this->queryActor)) >= 2) $entries['actor'] = ['Acteur', $this->queryActor];
        if (mb_strlen(trim($this->queryStudio)) >= 2) $entries['studio'] = ['Studio', $this->queryStudio];

        return $entries;
    }

    private function performSearch(int $requestedPage = 1): void
    {
        // Garde-fou serveur : le debounce côté navigateur ne suffit pas — chaque frappe déclenche
        // une requête Livewire, et une saisie rapide génère des clés de cache TMDB distinctes
        // (le cache de TmdbClient est par requête, 60 s). 30 recherches/minute par membre reste
        // largement au-dessus d'un usage réel tout en protégeant la clé API.
        $throttleKey = 'search:'.auth()->id();

        if (RateLimiter::tooManyAttempts($throttleKey, 30)) {
            $this->searchError = 'Trop de recherches en peu de temps, ralentissez un peu.';
            $this->hasSearched = true;

            return;
        }

        RateLimiter::hit($throttleKey, 60);

        $query = $this->currentQuery();
        // Les recherches simples affichent tout de suite les champs déjà renvoyés par TMDB.
        // Les détails par film ne sont nécessaires que pour appliquer des critères combinés.
        $needsLocalDetails = count($this->activeQueries()) > 1;
        $this->paginateRemotePages = ! $needsLocalDetails
            && ($this->searchMode === 'studio' || ($this->searchMode === 'title' && ! $this->minYear));
        $response = app(TmdbClient::class)->searchFilms(
            $query,
            $this->searchMode,
            $this->minYear,
            $needsLocalDetails,
            $this->paginateRemotePages ? $requestedPage : 1,
        );

        $this->results = [];
        $this->discardSearchResultsCache();
        $this->searchError = $response['error'];
        $this->hasSearched = true;
        $this->remoteTotalPages = max(1, (int) ($response['total_pages'] ?? 1));
        $this->remoteTotalResults = max(0, (int) ($response['total_results'] ?? count($response['results'])));
        $this->page = $this->paginateRemotePages
            ? min(max(1, $requestedPage), $this->remoteTotalPages)
            : 1;

        if (! empty($response['results'])) {
            $this->searchResultsCacheKey = 'tmdb.search.state.'.auth()->id().'.'.Str::uuid();
            Cache::put($this->searchResultsCacheKey, $response['results'], now()->addHours(6));
            $this->syncVisibleResults();
        }
    }

    public function setRoleFilter(string $filter): void
    {
        abort_unless(in_array($filter, ['all', 'acting', 'voice'], true), 422);
        $this->roleFilter = $filter;
        $this->page = 1;
        $this->syncVisibleResults();
    }

    public function goToPage(int $page): void
    {
        if ($this->paginateRemotePages) {
            $page = min(max(1, $page), $this->remoteTotalPages);
            if ($page !== $this->page) {
                $this->performSearch($page);
            }

            return;
        }

        $this->page = max(1, $page);
        $this->syncVisibleResults();
    }

    public function retrySearch(): void
    {
        $mode = $this->primaryMode();
        if ($mode === null) {
            return;
        }

        $this->searchMode = $mode;
        $this->performSearch($this->page);
    }

    /**
     * La filmographie complète reste côté serveur. Seule la page visible est conservée dans
     * l'état Livewire, pour que chaque clic (notamment l'ouverture d'une fiche) n'envoie pas
     * toute la liste dans le corps POST.
     *
     * @return array<int, array<string, mixed>>
     */
    private function allSearchResults(): array
    {
        if ($this->searchResultsCacheKey) {
            $cached = Cache::get($this->searchResultsCacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        return $this->results;
    }

    private function discardSearchResultsCache(): void
    {
        if ($this->searchResultsCacheKey) {
            Cache::forget($this->searchResultsCacheKey);
        }

        $this->searchResultsCacheKey = null;
    }

    private function syncVisibleResults(): void
    {
        $filtered = $this->filteredResults();
        $totalPages = $this->paginateRemotePages
            ? $this->remoteTotalPages
            : max(1, (int) ceil(count($filtered) / self::PER_PAGE));
        $this->page = min($this->page, $totalPages);
        $visible = $this->paginateRemotePages
            ? $filtered
            : array_slice($filtered, ($this->page - 1) * self::PER_PAGE, self::PER_PAGE);

        // Les descriptions ne sont pas nécessaires sur les cartes de recherche. Elles sont
        // chargées dans la fiche du film, et les exclure garde l'état Livewire léger.
        $this->results = array_map(fn ($movie) => array_intersect_key($movie, array_flip([
            'tmdb_id', 'title', 'year', 'release_date', 'poster_url', 'type', 'tmdb_rating',
            'director', 'actors', 'studio',
        ])), $visible);
    }

    /**
     * Applique en filtres locaux supplémentaires les champs qui n'ont pas servi de requête TMDB
     * principale (sous-chaîne sur titre/réalisateur, ou distinction rôle joué/doublage pour un
     * acteur), afin que les résultats satisfassent tous les champs remplis à la fois.
     */
    private function filteredResults(): array
    {
        $results = collect($this->allSearchResults());

        if ($this->searchMode !== 'title' && mb_strlen(trim($this->queryTitle)) >= 2) {
            $needle = mb_strtolower(trim($this->queryTitle));
            $results = $results->filter(fn($m) => str_contains(mb_strtolower($m['title'] ?? ''), $needle));
        }

        if ($this->searchMode !== 'director' && mb_strlen(trim($this->queryDirector)) >= 2) {
            $needle = mb_strtolower(trim($this->queryDirector));
            $results = $results->filter(fn($m) => str_contains(mb_strtolower($m['director'] ?? ''), $needle));
        }

        if ($this->searchMode !== 'actor' && mb_strlen(trim($this->queryActor)) >= 2) {
            $needle = mb_strtolower(trim($this->queryActor));
            $results = $results->filter(fn($m) => str_contains(mb_strtolower($m['actors'] ?? ''), $needle));
        }

        if ($this->searchMode !== 'studio' && mb_strlen(trim($this->queryStudio)) >= 2) {
            $needle = mb_strtolower(trim($this->queryStudio));
            $results = $results->filter(fn($m) => str_contains(mb_strtolower($m['studio'] ?? ''), $needle));
        }

        if ($this->searchMode === 'actor' && $this->roleFilter !== 'all') {
            $wantVoice = $this->roleFilter === 'voice';
            $results = $results->filter(fn($m) => (bool) ($m['is_voice'] ?? false) === $wantVoice);
        }

        return $results->values()->all();
    }

    public function clearSearch(): void
    {
        $this->queryTitle = '';
        $this->queryDirector = '';
        $this->queryActor = '';
        $this->queryStudio = '';
        $this->minYear = null;
        $this->results = [];
        $this->discardSearchResultsCache();
        $this->hasSearched = false;
        $this->searchError = null;
        $this->roleFilter = 'all';
        $this->page = 1;
        $this->paginateRemotePages = false;
        $this->remoteTotalPages = 1;
        $this->remoteTotalResults = 0;
    }

    public function with(): array
    {
        $filtered = $this->filteredResults();
        $totalPages = $this->paginateRemotePages
            ? $this->remoteTotalPages
            : max(1, (int) ceil(count($filtered) / self::PER_PAGE));
        $resultsTotal = $this->paginateRemotePages ? $this->remoteTotalResults : count($filtered);
        $this->page = min($this->page, $totalPages);
        $pageResults = $this->paginateRemotePages
            ? $filtered
            : array_slice($filtered, ($this->page - 1) * self::PER_PAGE, self::PER_PAGE);

        $roleCounts = null;
        if ($this->searchMode === 'actor') {
            $roleCounts = [
                'acting' => collect($this->allSearchResults())->filter(fn($m) => empty($m['is_voice']))->count(),
                'voice' => collect($this->allSearchResults())->filter(fn($m) => !empty($m['is_voice']))->count(),
            ];
        }

        // Films de cette page déjà présents dans la watchlist (quel que soit le statut), pour que
        // la vue puisse griser la carte et remplacer les boutons d'ajout par un badge de statut.
        $inList = WatchlistItem::statusesByTmdbId(collect($pageResults)->pluck('tmdb_id'));

        return [
            'pageResults' => $pageResults,
            'resultsTotal' => $resultsTotal,
            'totalPages' => $totalPages,
            'roleCounts' => $roleCounts,
            'inList' => $inList,
        ];
    }
}
