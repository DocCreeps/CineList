{{--
    Barre de navigation principale, utilisée par le layout sur toutes les pages.
    Pour ajouter/retirer/renommer un lien de nav : modifier uniquement le tableau ci-dessous.
--}}
@php
    $links = [
        'home' => 'Accueil',
        'watchlist.dashboard' => 'Tableau de bord',
        'search.index' => 'Recherche',
        'upcoming.index' => 'À venir',
        'stats.index' => 'Bilan',
    ];
@endphp

<header class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between lg:py-5">
    <a href="{{ route('home') }}" class="group flex items-center gap-3.5" wire:navigate>
        <span class="marquee-pulse grid h-11 w-11 place-items-center rounded-2xl bg-gradient-to-br from-amber-500 to-red-600 text-xl font-black text-white shadow-lg shadow-amber-950/40 ring-1 ring-amber-400/30 transition-transform duration-300 group-hover:scale-105">🍿</span>
        <span>
            <span class="block text-2xl font-black tracking-wider uppercase text-zinc-100 group-hover:text-amber-400 transition-colors">Cinélist</span>
            <span class="block text-[10px] font-bold uppercase tracking-[0.2em] text-zinc-500">Watch & Rewatch</span>
        </span>
    </a>

    <nav tabindex="0" class="-mx-4 flex w-[calc(100%+2rem)] flex-nowrap items-center gap-1.5 overflow-x-auto px-4 pb-1 scrollbar-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-400 sm:mx-0 sm:w-auto sm:max-w-full sm:flex-wrap sm:justify-end sm:overflow-visible sm:px-0 sm:pb-0" aria-label="Navigation principale">
        @foreach ($links as $routeName => $label)
        <a href="{{ route($routeName) }}" wire:navigate
            aria-current="{{ request()->routeIs($routeName) ? 'page' : 'false' }}"
            @class([
                'min-h-11 shrink-0 whitespace-nowrap rounded-xl px-3.5 py-2.5 text-xs font-bold uppercase tracking-wide transition',
                'bg-amber-500 text-zinc-950 shadow-lg shadow-amber-950/40' => request()->routeIs($routeName),
                'text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800/60' => ! request()->routeIs($routeName),
            ])>
            {{ $label }}
        </a>
        @endforeach

        <form method="POST" action="{{ route('logout') }}" class="ml-2 flex shrink-0 items-center gap-2.5 border-l border-zinc-800 pl-3">
            @csrf
            @if (auth()->user()->isAdmin())
                <a href="{{ route('admin.invitations') }}" wire:navigate
                    @class([
                        'min-h-11 rounded-xl px-3 py-2.5 text-xs font-bold uppercase tracking-wide transition',
                        'bg-amber-500 text-zinc-950 shadow-lg shadow-amber-950/40' => request()->routeIs('admin.*'),
                        'text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800/60' => ! request()->routeIs('admin.*'),
                    ])>
                    Admin
                </a>
            @endif
            @if (auth()->user()->isDemo())
                <span title="Compte fictif : vos modifications n'affectent aucun vrai compte et sont effacées au bout de {{ config('demo.sandbox_ttl_hours') }} h." class="min-h-11 rounded-xl border border-amber-500/40 px-3 py-2.5 text-xs font-bold uppercase tracking-wide text-amber-400">
                    Démo · données fictives
                </span>
            @else
                <a href="{{ route('settings.profile') }}" wire:navigate class="min-h-11 rounded-xl px-3 py-2.5 text-xs font-bold uppercase tracking-wide text-zinc-400 transition hover:bg-zinc-800/60 hover:text-zinc-100">
                    {{ auth()->user()->name }}
                </a>
            @endif
            <button type="submit" class="min-h-11 rounded-xl px-3 py-2.5 text-xs font-bold uppercase tracking-wide text-zinc-400 transition hover:bg-zinc-800/60 hover:text-red-400">
                Déconnexion
            </button>
        </form>
    </nav>
</header>
