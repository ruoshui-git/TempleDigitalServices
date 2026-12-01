<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { edit as editLanguage } from '@/routes/appearance';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';

const links = [
    { key: 'profile', href: editProfile() },
    { key: 'security', href: editSecurity() },
    { key: 'language', href: editLanguage() },
];

const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <div class="space-y-6">
        <h1>{{ $t('settings') }}</h1>
        <div class="grid gap-6 md:grid-cols-[12rem_minmax(0,36rem)]">
            <nav
                class="flex flex-wrap items-start gap-2 md:flex-col"
                :aria-label="$t('settings')"
            >
                <Button
                    v-for="item in links"
                    :key="item.key"
                    as-child
                    variant="ghost"
                >
                    <Link
                        :href="item.href"
                        :aria-current="
                            isCurrentOrParentUrl(item.href) ? 'page' : undefined
                        "
                    >
                        {{ $t(item.key) }}
                    </Link>
                </Button>
            </nav>
            <div class="min-w-0 space-y-8"><slot /></div>
        </div>
    </div>
</template>
