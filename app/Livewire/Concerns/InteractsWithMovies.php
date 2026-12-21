<?php

namespace App\Livewire\Concerns;

use App\Actions\Watchlist\AddCollectionToWatchlist;
use App\Actions\Watchlist\AddMovieToWatchlist;
use App\Actions\Watchlist\UpdateWatchlistItemStatus;
use App\Enums\WatchStatus;
use App\Models\WatchlistItem;
use App\Services\TmdbClient;
use App\Support\Movies\ReleaseWindow;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Comportement partagé par toutes les pages qui listent des films TMDB (résultats
 * de recherche, sorties à venir) : ouverture de la modale de détails et ajout d'un
 * film à la watchlist. $results est la liste actuellement affichée sur la page ; elle ne sert
 * que de repli d'AFFICHAGE pour la modale de détails quand TMDB ne répond pas. Étant une
 * propriété publique (donc modifiable depuis le navigateur), elle n'alimente jamais un ajout
 * en base : voir AddMovieToWatchlist.
 */
trait InteractsWithMovies
{
    public array $results = [];

    public ?array $selectedMovie = null;
    public bool $showModal = false;
    public bool $isLoadingMovieDetails = false;
    public bool $isLoadingMovieExtras = false;
    public bool $movieDetailsError = false;
    public ?string $movieDetailsLoadedFor = null;
    public ?string $movieExtrasLoadedFor = null;

    /** IDs d’ajouts récents que l’utilisateur peut encore annuler depuis un toast. */
    #[Locked]
    public array $undoableAddedItems = [];

    /** Panneau « Casting complet » ouvert par-dessus la modale de détails. */
    public bool $showCast = false;

    /** Ouvre d'abord la fiche avec les informations déjà présentes dans la liste ou la watchlist. */
    public function showDetails(string $tmdbId): void
    {
        // Un identifiant TMDB est toujours numérique ; rejette toute autre valeur avant de
        // l'interpoler dans l'URL de l'API et dans les clés de cache (voir TmdbClient).
        abort_unless(ctype_digit($tmdbId), 422);

        $this->showCast = false;
        $item = WatchlistItem::whereTmdbId($tmdbId)->first();
        $fallback = collect($this->results)->firstWhere('tmdb_id', $tmdbId);

        $this->selectedMovie = [
            'tmdb_id' => $tmdbId,
            'title' => $item?->title ?? $fallback['title'] ?? 'Chargement…',
            'year' => $item?->year ?? $fallback['year'] ?? null,
            'poster_url' => $item?->poster_url ?? $fallback['poster_url'] ?? null,
            'director' => $item?->director ?? $fallback['director'] ?? null,
            'actors' => $item?->actors ?? $fallback['actors'] ?? null,
            'studio' => $item?->studio ?? $fallback['studio'] ?? null,
            'plot' => $item?->plot ?? $fallback['plot'] ?? null,
            'genre' => $item?->genre,
            'runtime' => $item?->runtime,
            'tmdb_rating' => $item?->tmdb_rating ?? $fallback['tmdb_rating'] ?? null,
            'trailer_key' => null,
            'trailer_lang' => null,
            'similar' => [],
            'collection' => null,
            'watch_providers' => ['link' => null, 'flatrate' => [], 'rent' => [], 'buy' => []],
            ...$this->extraDetails(null),
            'release_date' => $fallback['release_date'] ?? null,
            'item_id' => $item?->id,
            'note' => $item?->note,
            'status' => $item?->status?->value,
            'personal_rating' => $item?->personal_rating,
            'watch_count' => $item?->watch_count,
            'first_watched_source' => $item?->first_watched_source?->value,
        ];

        $this->movieDetailsLoadedFor = null;
        $this->movieExtrasLoadedFor = null;
        $this->movieDetailsError = false;
        $this->isLoadingMovieDetails = true;
        $this->isLoadingMovieExtras = true;
        $this->showModal = true;
    }

    /** Charge les informations principales après l'affichage du cadre de la fiche. */
    public function loadMovieDetails(TmdbClient $tmdb): void
    {
        if (! $this->showModal || empty($this->selectedMovie['tmdb_id'])) {
            return;
        }

        $tmdbId = (string) $this->selectedMovie['tmdb_id'];
        abort_unless(ctype_digit($tmdbId), 422);
        if ($this->movieDetailsLoadedFor === $tmdbId || ! $this->isLoadingMovieDetails) {
            return;
        }

        // Garde-fou serveur contre les ouvertures automatisées de fiches.
        $throttleKey = 'movie-details:'.auth()->id();
        if (RateLimiter::tooManyAttempts($throttleKey, 40)) {
            $this->isLoadingMovieDetails = false;
            $this->isLoadingMovieExtras = false;
            $this->movieDetailsError = true;
            $this->dispatch('toast', message: 'Trop de requêtes en peu de temps, patientez une minute.', type: 'error');
            return;
        }
        RateLimiter::hit($throttleKey, 60);

        $fetched = $tmdb->find($tmdbId);
        if ($fetched) {
            $this->movieDetailsError = false;
            $this->selectedMovie = [
                ...$this->selectedMovie,
                'title' => $fetched['title'] ?? $this->selectedMovie['title'],
                'year' => $fetched['year'] ?? $this->selectedMovie['year'],
                'poster_url' => $fetched['poster_url'] ?? $this->selectedMovie['poster_url'],
                'director' => $this->selectedMovie['director'] ?? $fetched['director'] ?? null,
                'actors' => $this->selectedMovie['actors'] ?? $fetched['actors'] ?? null,
                'studio' => $this->selectedMovie['studio'] ?? $fetched['studio'] ?? null,
                'plot' => $this->selectedMovie['plot'] ?? $fetched['plot'] ?? null,
                'genre' => $this->selectedMovie['genre'] ?? $fetched['genre'] ?? null,
                'runtime' => $this->selectedMovie['runtime'] ?? $fetched['runtime'] ?? null,
                'tmdb_rating' => $this->selectedMovie['tmdb_rating'] ?? $fetched['tmdb_rating'] ?? null,
                'trailer_key' => $fetched['trailer_key'] ?? null,
                'trailer_lang' => $fetched['trailer_lang'] ?? null,
                ...$this->extraDetails($fetched),
                'collection' => ! empty($fetched['collection_id'])
                    ? ['id' => $fetched['collection_id'], 'name' => $fetched['collection_name']]
                    : null,
            ];
        } else {
            $this->movieDetailsError = true;
            if (empty($this->selectedMovie['title']) || $this->selectedMovie['title'] === 'Chargement…') {
                $this->selectedMovie['title'] = 'Fiche indisponible';
            }
        }

        $this->movieDetailsLoadedFor = $tmdbId;
        $this->isLoadingMovieDetails = false;
        $this->dispatch('movie-main-details-loaded', tmdbId: $tmdbId);
    }

    /** Relance le chargement TMDB en gardant l'aperçu déjà affiché dans la fiche. */
    public function retryMovieDetails(TmdbClient $tmdb): void
    {
        if (! $this->showModal || empty($this->selectedMovie['tmdb_id'])) {
            return;
        }

        $this->movieDetailsLoadedFor = null;
        $this->movieDetailsError = false;
        $this->isLoadingMovieDetails = true;
        $this->loadMovieDetails($tmdb);
    }

    /** Charge recommandations et plateformes après l'affichage des détails principaux. */
    public function loadMovieExtras(TmdbClient $tmdb): void
    {
        if (! $this->showModal || empty($this->selectedMovie['tmdb_id'])) {
            return;
        }

        $tmdbId = (string) $this->selectedMovie['tmdb_id'];
        abort_unless(ctype_digit($tmdbId), 422);
        if ($this->movieExtrasLoadedFor === $tmdbId || ! $this->isLoadingMovieExtras) {
            return;
        }

        $this->selectedMovie = [
            ...$this->selectedMovie,
            'similar' => $tmdb->similarFilms($tmdbId),
            'watch_providers' => $tmdb->watchProviders($tmdbId),
        ];
        $this->movieExtrasLoadedFor = $tmdbId;
        $this->isLoadingMovieExtras = false;
    }

    /**
     * Note personnelle de 1 à 5 étoiles, annulée si on reclique la même étoile. Placée dans ce
     * trait partagé (et pas seulement dans Dashboard) pour que la notation fonctionne aussi
     * depuis la modale de détails, incluse sur les pages recherche, à venir et accueil.
     */
    public function setPersonalRating(int $id, int $rating): void
    {
        abort_unless(in_array($rating, [1, 2, 3, 4, 5], true), 422);
        $item = WatchlistItem::findOrFail($id);
        $newRating = $item->personal_rating === $rating ? null : $rating;
        $item->update(['personal_rating' => $newRating]);

        $this->dispatch('toast', message: $newRating === null
            ? "Note de « {$item->title} » retirée."
            : "Note de « {$item->title} » : {$newRating}/5.");

        // Garde la modale ouverte synchronisée si elle affiche ce même film.
        if ($this->selectedMovie && ($this->selectedMovie['item_id'] ?? null) === $id) {
            $this->selectedMovie['personal_rating'] = $newRating;
        }
    }

    /**
     * Change le statut d'un film (à voir / vu / à revoir), y compris depuis la modale de détails
     * — d'où le fait que cette méthode vit dans ce trait partagé plutôt que dans le seul Dashboard.
     * `$firstWatchedSource` (cinéma/streaming) est optionnel : voir UpdateWatchlistItemStatus.
     */
    public function setStatus(int $id, string $status, UpdateWatchlistItemStatus $action, ?string $firstWatchedSource = null): void
    {
        $item = WatchlistItem::findOrFail($id);
        $changed = $item->status->value !== $status;

        $action->handle($item, $status, $firstWatchedSource);

        // Recliquer sur le statut déjà actif ne change rien : pas de notification.
        if ($changed) {
            $this->dispatch('toast', message: match (WatchStatus::from($status)) {
                WatchStatus::ToWatch => "« {$item->title} » remis dans « À voir ».",
                WatchStatus::Watched => "« {$item->title} » marqué comme vu.",
                WatchStatus::ToRewatch => "« {$item->title} » ajouté à « À revoir ».",
            });
        }

        // Garde la modale ouverte synchronisée si elle affiche ce même film (statut, source de la
        // 1ère fois, et nombre de fois vu, qui peut s'être incrémenté automatiquement).
        if ($this->selectedMovie && ($this->selectedMovie['item_id'] ?? null) === $id) {
            $item->refresh();
            $this->selectedMovie['status'] = $item->status->value;
            $this->selectedMovie['first_watched_source'] = $item->first_watched_source?->value;
            $this->selectedMovie['watch_count'] = $item->watch_count;
        }
    }

    /**
     * Correction manuelle du nombre de fois vu (le compteur s'incrémente sinon automatiquement à
     * chaque passage en "vu" — voir UpdateWatchlistItemStatus). Bornée à 0-999 pour éviter une
     * saisie farfelue depuis le champ numérique de la carte film. Refusée une fois le compteur
     * verrouillé (voir WatchlistItem::watchCountLocked()) : le champ est alors normalement caché
     * côté vue, ceci n'est qu'un filet de sécurité.
     */
    public function setWatchCount(int $id, int $watchCount): void
    {
        $item = WatchlistItem::findOrFail($id);
        if ($item->watchCountLocked()) {
            return;
        }

        $watchCount = max(0, min(999, $watchCount));
        $item->update(['watch_count' => $watchCount]);
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->showCast = false;
        $this->selectedMovie = null;
        $this->isLoadingMovieDetails = false;
        $this->isLoadingMovieExtras = false;
        $this->movieDetailsError = false;
        $this->movieDetailsLoadedFor = null;
        $this->movieExtrasLoadedFor = null;
    }

    /** Ouvre le panneau « Casting complet » du film affiché dans la modale. */
    public function openCast(): void
    {
        if ($this->selectedMovie && ! empty($this->selectedMovie['tmdb_id'])) {
            $this->showCast = true;
        }
    }

    public function closeCast(): void
    {
        $this->showCast = false;
    }

    /**
     * Casting complet et équipe technique du film affiché (voir TmdbClient::credits()). Propriété
     * calculée plutôt que publique : elle n'est ainsi pas sérialisée dans l'état Livewire envoyé à
     * chaque requête, et TmdbClient la garde en cache. Vide tant que le panneau est fermé.
     *
     * @return array{cast: array<int, array{name: string, character: ?string, photo_url: ?string}>, crew: array<string, string>, total: int}
     */
    #[Computed]
    public function fullCredits(): array
    {
        if (! $this->showCast || empty($this->selectedMovie['tmdb_id'])) {
            return ['cast' => [], 'crew' => [], 'total' => 0];
        }

        return app(TmdbClient::class)->credits($this->selectedMovie['tmdb_id']);
    }

    /**
     * Informations complémentaires de la fiche TMDB affichées dans la modale (titre original, slogan,
     * date de sortie, pays, langue, budget, recettes, scénaristes). Ces champs ne sont pas
     * enregistrés avec le film dans la liste : ils viennent toujours de TMDB (fiche en cache 24 h)
     * et restent à null si TMDB ne répond pas.
     *
     * @param  array<string, mixed>|null  $fetched  Résultat de TmdbClient::find().
     * @return array<string, mixed>
     */
    private function extraDetails(?array $fetched): array
    {
        return [
            'original_title' => $fetched['original_title'] ?? null,
            'tagline' => $fetched['tagline'] ?? null,
            'release_date' => $fetched['release_date'] ?? null,
            'countries' => $fetched['countries'] ?? null,
            'original_language' => $fetched['original_language'] ?? null,
            'budget' => $fetched['budget'] ?? null,
            'revenue' => $fetched['revenue'] ?? null,
            'writers' => $fetched['writers'] ?? null,
        ];
    }

    /**
     * Enregistre le champ "note" en texte libre de la modale de détails. Accessible uniquement
     * pour un film déjà dans la watchlist, `$selectedMovie['item_id']` n'étant renseigné que
     * dans ce cas.
     */
    public function saveNote(): void
    {
        if (! $this->selectedMovie || empty($this->selectedMovie['item_id'])) {
            return;
        }

        $note = trim((string) ($this->selectedMovie['note'] ?? ''));

        if (mb_strlen($note) > 2000) {
            $this->dispatch('toast', message: 'La note est limitée à 2000 caractères.', type: 'error');

            return;
        }

        $item = WatchlistItem::findOrFail($this->selectedMovie['item_id']);
        $item->update(['note' => $note !== '' ? $note : null]);
        $this->selectedMovie['note'] = $item->note;

        $this->dispatch('toast', message: 'Note enregistrée.');
    }

    /** Ouvre la modale d'un film "à voir" tiré au hasard, pour aider à choisir quoi regarder. */
    public function surpriseMe(): void
    {
        $item = WatchlistItem::where('status', WatchStatus::ToWatch->value)->inRandomOrder()->first();
        if (! $item) {
            $this->dispatch('toast', message: 'Aucun film "à voir" dans votre liste pour le moment.', type: 'info');
            return;
        }
        $this->showDetails($item->tmdb_id);
    }

    /** Délègue à ReleaseWindow ; conservé ici car Blade l'appelle via $this->releaseWindow(...). */
    public function releaseWindow(?string $releaseDate): string
    {
        return ReleaseWindow::classify($releaseDate);
    }

    public function add(TmdbClient $tmdb, AddMovieToWatchlist $action, string $tmdbId, string $source, string $status = 'to_watch'): void
    {
        abort_unless(ctype_digit($tmdbId), 422);

        $result = $action->handle($tmdb, $tmdbId, $source, $status);
        $item = $result['added'] ? WatchlistItem::whereTmdbId($tmdbId)->first() : null;

        if ($result['added'] && $item) {
            $now = now()->timestamp;
            $this->undoableAddedItems = array_filter(
                $this->undoableAddedItems,
                fn (int $expiresAt): bool => $expiresAt >= $now,
            );
            $this->undoableAddedItems[$item->id] = $now + 10;

            $this->dispatch(
                'toast',
                message: $result['message'],
                type: 'success',
                componentId: $this->getId(),
                undo: ['method' => 'undoAddedMovie', 'args' => [$item->id]],
            );
        } else {
            $this->dispatch('toast', message: $result['message'], type: $result['added'] ? 'success' : 'info');
        }

        // Si l'ajout vient de la fiche actuellement ouverte, bascule ses actions vers les
        // contrôles de statut et de note sans fermer la modale ni recharger le film.
        if ($item && $this->selectedMovie && ($this->selectedMovie['tmdb_id'] ?? null) === $tmdbId) {
            $this->movieDetailsError = false;
            $this->selectedMovie = [
                ...$this->selectedMovie,
                'item_id' => $item->id,
                'note' => $item->note,
                'status' => $item->status?->value,
                'personal_rating' => $item->personal_rating,
                'watch_count' => $item->watch_count,
                'first_watched_source' => $item->first_watched_source?->value,
            ];
        }
    }

    /** Annule uniquement l'ajout lié au toast encore affiché et appartenant au membre connecté. */
    public function undoAddedMovie(int $itemId): void
    {
        $expiresAt = $this->undoableAddedItems[$itemId] ?? null;
        if (! $expiresAt || $expiresAt < now()->timestamp) {
            unset($this->undoableAddedItems[$itemId]);
            $this->dispatch('toast', message: 'Le délai pour annuler cet ajout est dépassé.', type: 'info');

            return;
        }

        unset($this->undoableAddedItems[$itemId]);
        $item = WatchlistItem::find($itemId);
        if (! $item) {
            $this->dispatch('toast', message: 'Cet ajout n’est plus disponible à annuler.', type: 'info');

            return;
        }

        $tmdbId = $item->tmdb_id;
        $title = $item->title;
        $item->delete();

        if ($this->selectedMovie && ($this->selectedMovie['tmdb_id'] ?? null) === $tmdbId) {
            $this->selectedMovie = [
                ...$this->selectedMovie,
                'item_id' => null,
                'note' => null,
                'status' => null,
                'personal_rating' => null,
                'watch_count' => null,
                'first_watched_source' => null,
            ];
        }

        $this->dispatch('toast', message: "Ajout de « {$title} » annulé.", type: 'info');
    }

    /**
     * Ajoute d'un coup à la watchlist tous les films pas encore présents d'une collection TMDB
     * (une saga), chacun étiqueté "cinéma" ou "streaming" selon sa propre date de sortie,
     * exactement comme un ajout simple.
     */
    public function addCollection(int $collectionId, TmdbClient $tmdb, AddCollectionToWatchlist $action): void
    {
        $result = $action->handle($collectionId, $tmdb);
        $this->dispatch('toast', message: $result['message'], type: $result['added'] > 0 ? 'success' : 'info');
        $this->closeModal();
    }
}
