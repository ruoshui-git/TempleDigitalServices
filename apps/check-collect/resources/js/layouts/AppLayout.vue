<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { AppShell } from '@tds/design';
import LocaleToggle from '@/components/LocaleToggle.vue';
import { Button } from '@/components/ui/button';
import { Toaster } from '@/components/ui/sonner';
import { dashboard, logout } from '@/routes';
import { edit } from '@/routes/profile';

const page = usePage();
</script>

<template>
    <AppShell product-chinese="支票登记" product-english="Check Collect">
        <template #actions>
            <div class="flex flex-wrap items-center gap-2">
                <template v-if="page.props.auth.user">
                    <Button as-child variant="ghost"
                        ><Link :href="dashboard()">{{
                            $t(
                                page.props.auth.user.role === 'secretary'
                                    ? 'secretary.title'
                                    : 'dashboard',
                            )
                        }}</Link></Button
                    >
                    <Button as-child variant="ghost"
                        ><Link :href="edit()">{{
                            $t('settings')
                        }}</Link></Button
                    >
                    <Button as-child variant="ghost"
                        ><Link :href="logout()" as="button">{{
                            $t('logout')
                        }}</Link></Button
                    >
                </template>
                <LocaleToggle />
            </div>
        </template>
        <slot />
        <Toaster theme="light" />
    </AppShell>
</template>
