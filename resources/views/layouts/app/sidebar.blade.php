<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>

    <body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">

        @php
            $currentOrganization = request()->attributes->get('current_organization');
            $hasOrganization = $currentOrganization instanceof \App\Models\Organization;
        @endphp

        <flux:sidebar
            sticky
            collapsible="mobile"
            class="border-e border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900"
        >
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('Overview')" class="grid">
                    <flux:sidebar.item
                        icon="layout-grid"
                        :href="route('dashboard')"
                        :current="request()->routeIs('dashboard')"
                        wire:navigate
                    >
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                @if ($hasOrganization)
                    <flux:sidebar.group :heading="__('Workspace')" class="grid">
                        <flux:sidebar.item
                            icon="book-open-text"
                            :href="route('organizations.workspace', ['organization' => $currentOrganization->slug])"
                            :current="request()->routeIs('organizations.workspace')"
                            wire:navigate
                        >
                            {{ __('Overview') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item
                            icon="folder-git-2"
                            :href="route('organizations.properties.index', ['organization' => $currentOrganization->slug])"
                            :current="request()->routeIs('organizations.properties.*')"
                            wire:navigate
                        >
                            {{ __('Properties') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item
                            :href="route('organizations.units.index', ['organization' => $currentOrganization->slug])"
                            :current="request()->routeIs('organizations.units.*')"
                            wire:navigate
                        >
                            {{ __('Units') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item
                            :href="route('organizations.tenants.index', ['organization' => $currentOrganization->slug])"
                            :current="request()->routeIs('organizations.tenants.*')"
                            wire:navigate
                        >
                            {{ __('Tenants') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                    <div class="mx-3 my-3 border-t border-zinc-200 dark:border-zinc-800"></div>

                    <div class="px-3 pb-2">
                        <p class="text-xs font-medium uppercase tracking-wider text-zinc-400 dark:text-zinc-500">
                            {{ __('Current organization') }}
                        </p>

                        <p class="mt-1 truncate text-sm font-semibold text-zinc-800 dark:text-zinc-200">
                            {{ $currentOrganization->name }}
                        </p>
                    </div>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            <div class="border-t border-zinc-200 px-3 py-3 dark:border-zinc-800">
                <p class="text-xs text-zinc-400 dark:text-zinc-500">
                    {{ __('Habivanta Property Management') }}
                </p>
            </div>

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <flux:header class="border-b border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900 lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">
                                        {{ auth()->user()->name }}
                                    </flux:heading>

                                    <flux:text class="truncate">
                                        {{ auth()->user()->email }}
                                    </flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                        {{ __('Settings') }}
                    </flux:menu.item>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf

                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>