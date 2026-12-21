<article wire:key="movie-{{ $item->id }}" class="group relative flex flex-col overflow-hidden rounded-2xl bg-zinc-900/90 border border-zinc-800/80 transition duration-300 hover:-translate-y-1 hover:border-zinc-700 hover:shadow-2xl hover:shadow-amber-950/20">

    <!-- Conteneur de l'affiche -->
    <button wire:click="showDetails('{{ $item->tmdb_id }}')" class="relative aspect-[2/3] w-full cursor-pointer overflow-hidden bg-zinc-950 text-left" aria-label="Ouvrir la fiche de {{ $item->title }}">
        @if($item->poster_url)
        <img src="{{ $item->poster_url }}" alt="Affiche de {{ $item->title }}" class="h-full w-full object-cover transition duration-500 group-hover:scale-105 group-hover:opacity-90">
        @else
        <div class="grid h-full w-full place-items-center p-4 text-center font-serif text-xl text-zinc-700">
            {{ $item->title }}
        </div>
        @endif

        <!-- Badges en surimpression : décalés à gauche pour laisser la place à la case de sélection épinglée dans le même coin,
             but only while that checkbox is actually visible (hover/focus, or the film is already
             selected) — otherwise the date badge stays flush left. -->
        <div @class([ 'absolute inset-x-0 top-0 flex items-center justify-between gap-2 py-3 pr-3 bg-gradient-to-b from-black/80 via-black/40 to-transparent transition-[padding]' , 'pl-11'=> in_array($item->id, $selectedIds ?? []),
            'pl-3 group-hover:pl-11 group-focus-within:pl-11' => !in_array($item->id, $selectedIds ?? []),
            ])>
            <span class="rounded-lg bg-black/60 backdrop-blur-md px-2 py-1 text-[11px] font-bold text-zinc-300 border border-white/10">
                {{ $item->year ?: '—' }}
            </span>
            @if($item->tmdb_rating)
            <span class="flex items-center gap-1 rounded-lg bg-amber-400 backdrop-blur-md px-2 py-1 text-[11px] font-black text-zinc-950 shadow-md">
                ★ {{ $item->tmdb_rating }}
            </span>
            @endif
        </div>
    </button>

    <!-- Case de sélection, pour la barre d'actions groupées : reste discrète tant qu'elle n'est ni survolée ni cochée, pour ne pas concurrencer le badge de l'année -->
    <label @class([ 'absolute left-2 top-2 z-20 grid h-10 w-10 cursor-pointer place-items-center rounded-md border border-white/20 bg-black/70 backdrop-blur-md transition-opacity' , 'opacity-100'=> in_array($item->id, $selectedIds ?? []),
        'opacity-0 group-hover:opacity-100 focus-within:opacity-100' => !in_array($item->id, $selectedIds ?? []),
        ]) title="Sélectionner">
        <input type="checkbox" wire:click="toggleSelect({{ $item->id }})" @checked(in_array($item->id, $selectedIds ?? [])) aria-label="Sélectionner {{ $item->title }}" class="h-5 w-5 accent-amber-500">
    </label>

    <!-- Informations du film -->
    <div class="flex flex-1 flex-col justify-between p-4">
        <div>
            <h3 class="line-clamp-1 font-bold text-zinc-100 text-base group-hover:text-amber-400 transition-colors" title="{{ $item->title }}">
                {{ $item->title }}
            </h3>
            <p class="mt-0.5 line-clamp-1 text-xs text-zinc-500">
                {{ $item->genre ?: 'Film' }}
            </p>
            <p class="mt-1 text-[11px] font-semibold {{ $item->source === \App\Enums\WatchSource::Streaming ? 'text-violet-400' : 'text-amber-400' }}">
                {{ $item->source === \App\Enums\WatchSource::Streaming ? 'Streaming' : 'Cinéma' }}
            </p>
            @if ($item->first_watched_source)
            <p class="mt-0.5 text-[10px] text-zinc-500">1ère fois : {{ $item->first_watched_source === \App\Enums\WatchSource::Streaming ? 'streaming' : 'cinéma' }}</p>
            @endif

            <!-- Nombre de fois vu : s'incrémente tout seul à chaque passage en "vu". Reste corrigeable
                 à la main tant qu'aucun vrai revisionnage n'a eu lieu (voir WatchlistItem::watchCountLocked()). -->
            @if(in_array($item->status, \App\Enums\WatchStatus::seen(), true))
            <div class="mt-1.5 flex items-center gap-1.5">
                <span class="text-[10px] uppercase tracking-wide text-zinc-500">Vu</span>
                @if ($item->watchCountLocked())
                <span title="Nombre de fois vu (verrouillé après un revisionnage)" class="grid h-9 w-14 place-items-center rounded-md border border-zinc-800/60 bg-zinc-950/40 text-xs font-bold text-zinc-400">{{ $item->watch_count }}</span>
                @else
                <input
                    type="number"
                    min="0"
                    max="999"
                    value="{{ $item->watch_count }}"
                    wire:change="setWatchCount({{ $item->id }}, $event.target.value)"
                    title="Nombre de fois vu (modifiable)"
                    class="h-9 w-14 rounded-md border border-zinc-800 bg-zinc-950/80 px-1.5 text-center text-xs font-bold text-zinc-200 focus:border-amber-500/50 focus:ring-1 focus:ring-amber-500/50"
                >
                @endif
                <span class="text-[10px] text-zinc-500">fois</span>
            </div>
            @endif

            <!-- Priorité -->
            <div class="mt-2 flex items-center gap-1" role="group" aria-label="Priorité">
                @foreach (['1' => 'Haute', '2' => 'Moyenne', '3' => 'Basse'] as $level => $label)
                <button wire:click="setPriority({{ $item->id }}, {{ $level }})" title="Priorité {{ $label }}" aria-label="Définir la priorité {{ strtolower($label) }} pour {{ $item->title }}" @class(['min-h-9 rounded-md px-2 py-1 text-[10px] font-bold uppercase tracking-wide transition', 'bg-amber-950/80 text-amber-400 border border-amber-800/50'=> (int) $item->priority === (int) $level, 'text-zinc-600 border border-transparent hover:text-zinc-300 hover:bg-zinc-800/60' => (int) $item->priority !== (int) $level])>
                    {{ $label }}
                </button>
                @endforeach
            </div>

            <!-- Note personnelle : n'a de sens qu'une fois le film réellement vu -->
            @if(in_array($item->status, \App\Enums\WatchStatus::seen(), true))
            <div class="mt-2 flex items-center gap-0.5" role="group" aria-label="Votre note">
                @for ($star = 1; $star <= 5; $star++) <button wire:click="setPersonalRating({{ $item->id }}, {{ $star }})" title="Noter {{ $star }}/5" aria-label="Noter {{ $item->title }} {{ $star }} sur 5" class="grid h-9 w-9 place-items-center text-base leading-none transition {{ $star <= ($item->personal_rating ?? 0) ? 'text-amber-400' : 'text-zinc-700 hover:text-zinc-500' }}">★</button>
                    @endfor
            </div>
            @endif
        </div>

        <div class="mt-4 flex items-center justify-between pt-3 border-t border-zinc-800/80">
            <div class="flex items-center gap-1" role="group" aria-label="Statut de visionnage">
                <button
                    wire:click="setStatus({{ $item->id }}, 'to_watch')"
                    wire:loading.attr="disabled"
                    wire:target="setStatus"
                    @disabled($item->alreadyWatched())
                    aria-label="Marquer {{ $item->title }} à voir"
                    title="{{ $item->alreadyWatched() ? 'Déjà vu : ne peut plus repasser en à voir' : 'Marquer à voir' }}"
                    @class(['grid h-10 w-10 place-items-center rounded-lg text-base font-bold transition disabled:cursor-not-allowed disabled:opacity-40', 'bg-amber-950/80 text-amber-400 border border-amber-800/50'=> $item->status === \App\Enums\WatchStatus::ToWatch, 'text-zinc-600 border border-transparent hover:text-zinc-300 hover:bg-zinc-800/60' => $item->status !== 'to_watch', 'opacity-30 cursor-not-allowed hover:bg-transparent hover:text-zinc-600' => $item->alreadyWatched()])
                >○</button>
                <button wire:click="setStatus({{ $item->id }}, 'watched')" wire:loading.attr="disabled" wire:target="setStatus" aria-label="Marquer {{ $item->title }} comme vu" title="Marquer comme vu" @class(['grid h-10 w-10 place-items-center rounded-lg text-base font-bold transition disabled:cursor-wait disabled:opacity-50', 'bg-emerald-950/80 text-emerald-400 border border-emerald-800/50'=> $item->status === \App\Enums\WatchStatus::Watched, 'text-zinc-600 border border-transparent hover:text-zinc-300 hover:bg-zinc-800/60' => $item->status !== 'watched'])>✓</button>
                {{-- Toujours une bascule directe, sans rien imposer : le choix cinéma/streaming reste optionnel (ci-dessous). --}}
                <button wire:click="setStatus({{ $item->id }}, 'to_rewatch')" wire:loading.attr="disabled" wire:target="setStatus" aria-label="Marquer {{ $item->title }} à revoir" title="Marquer à revoir" @class(['grid h-10 w-10 place-items-center rounded-lg text-base font-bold transition disabled:cursor-wait disabled:opacity-50', 'bg-sky-950/80 text-sky-400 border border-sky-800/50'=> $item->status === \App\Enums\WatchStatus::ToRewatch, 'text-zinc-600 border border-transparent hover:text-zinc-300 hover:bg-zinc-800/60' => $item->status !== 'to_rewatch'])>↺</button>
            </div>
            <button
                type="button"
                x-on:click="$store.confirmModal.open(@js('Retirer ce film de votre liste ?'), $wire, 'remove', [{{ $item->id }}])"
                class="grid h-10 w-10 place-items-center rounded-lg text-zinc-600 transition hover:bg-red-950/40 hover:text-red-400"
                title="Retirer de la liste"
                aria-label="Retirer {{ $item->title }} de la liste"
            >
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                </svg>
            </button>
        </div>

        @if ($item->status === \App\Enums\WatchStatus::ToRewatch && ! $item->first_watched_source)
        {{-- Choix mis en évidence (pas caché derrière un "?") : optionnel, mais explicite sur ce qu'il signifie. --}}
        <div class="mt-2 flex flex-wrap items-center gap-1.5 rounded-lg border border-dashed border-sky-800/50 bg-sky-950/10 px-2 py-1.5">
            <span class="text-[10px] leading-tight text-zinc-400">Vu la 1ère fois :</span>
            <button type="button" wire:click="setStatus({{ $item->id }}, 'to_rewatch', 'cinema')" title="Vu la 1ère fois au cinéma" class="rounded-md bg-zinc-900/80 px-2 py-1 text-[10px] font-bold text-amber-400 transition hover:bg-amber-950/60">🎬 Cinéma</button>
            <button type="button" wire:click="setStatus({{ $item->id }}, 'to_rewatch', 'streaming')" title="Vu la 1ère fois en streaming" class="rounded-md bg-zinc-900/80 px-2 py-1 text-[10px] font-bold text-violet-400 transition hover:bg-violet-950/60">📺 Streaming</button>
        </div>
        @endif
    </div>
</article>
