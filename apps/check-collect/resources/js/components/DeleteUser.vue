<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { useTemplateRef } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Label } from '@/components/ui/label';

const passwordInput = useTemplateRef('passwordInput');
</script>

<template>
    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('deleteAccount')"
            :description="$t('deleteDescription')"
        />
        <div
            class="space-y-4 rounded-lg border border-tds-error bg-tds-error-tint p-4"
        >
            <AlertDialog>
                <AlertDialogTrigger as-child>
                    <Button
                        variant="destructive"
                        data-test="delete-user-button"
                        >{{ $t('deleteAccount') }}</Button
                    >
                </AlertDialogTrigger>
                <AlertDialogContent>
                    <Form
                        v-bind="ProfileController.destroy.form()"
                        reset-on-success
                        @error="() => passwordInput?.focus()"
                        :options="{
                            preserveScroll: true,
                        }"
                        class="space-y-6"
                        v-slot="{ errors, processing, reset, clearErrors }"
                    >
                        <header class="space-y-3">
                            <AlertDialogTitle>{{
                                $t('deleteQuestion')
                            }}</AlertDialogTitle>
                            <AlertDialogDescription>
                                {{ $t('deleteConfirmation') }}
                            </AlertDialogDescription>
                        </header>

                        <div class="grid gap-2">
                            <Label for="delete-password">{{
                                $t('password')
                            }}</Label>
                            <PasswordInput
                                id="delete-password"
                                name="password"
                                ref="passwordInput"
                            />
                            <InputError :message="errors.password" />
                        </div>

                        <div class="flex flex-wrap justify-end gap-2">
                            <AlertDialogCancel
                                @click="
                                    () => {
                                        clearErrors();
                                        reset();
                                    }
                                "
                            >
                                {{ $t('cancel') }}
                            </AlertDialogCancel>

                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="processing"
                                data-test="confirm-delete-user-button"
                            >
                                {{ $t('deleteAccount') }}
                            </Button>
                        </div>
                    </Form>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    </div>
</template>
