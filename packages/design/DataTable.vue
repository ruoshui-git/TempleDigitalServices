<script setup lang="ts" generic="TData">
import {
    FlexRender,
    getCoreRowModel,
    getFilteredRowModel,
    getSortedRowModel,
    useVueTable,
} from '@tanstack/vue-table';
import type { ColumnDef } from '@tanstack/vue-table';
import { ArrowDown, ArrowDownUp, ArrowUp } from '@lucide/vue';
import { useId, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCaption,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from './ui/table';

const props = defineProps<{
    columns: ColumnDef<TData, any>[];
    rows: TData[];
    caption: string;
    getRowId?: (row: TData) => string;
}>();

const { t } = useI18n();
const searchId = useId();
const search = useTemplateRef('search');
const table = useVueTable({
    get data() {
        return props.rows;
    },
    get columns() {
        return props.columns;
    },
    getRowId: props.getRowId,
    getCoreRowModel: getCoreRowModel(),
    getFilteredRowModel: getFilteredRowModel(),
    getSortedRowModel: getSortedRowModel(),
    enableMultiSort: false,
    globalFilterFn: 'includesString',
});

function focusSearch(event: KeyboardEvent) {
    if (event.key !== '/') return;
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey)
        return;
    if (
        event.target instanceof Element &&
        event.target.closest(
            'input, textarea, select, [contenteditable], [role="textbox"]',
        )
    )
        return;
    event.preventDefault();
    search.value?.$el?.focus();
}
</script>

<template>
    <section class="space-y-3" @keydown="focusSearch">
        <div class="grid max-w-sm gap-2">
            <Label :for="searchId">{{ t('design.table.search') }}</Label>
            <Input
                :id="searchId"
                ref="search"
                type="search"
                :model-value="table.getState().globalFilter ?? ''"
                @update:model-value="table.setGlobalFilter(String($event))"
            />
        </div>

        <Table
            tabindex="0"
            role="region"
            :aria-label="caption"
            class="text-[length:var(--tds-small-size)]"
        >
            <TableCaption class="sr-only">{{ caption }}</TableCaption>
            <TableHeader>
                <TableRow
                    v-for="group in table.getHeaderGroups()"
                    :key="group.id"
                >
                    <TableHead
                        v-for="header in group.headers"
                        :key="header.id"
                        :colspan="header.colSpan"
                        :scope="header.subHeaders.length ? 'colgroup' : 'col'"
                        :aria-sort="
                            header.column.getIsSorted() === 'asc'
                                ? 'ascending'
                                : header.column.getIsSorted() === 'desc'
                                  ? 'descending'
                                  : undefined
                        "
                    >
                        <template v-if="!header.isPlaceholder">
                            <Button
                                v-if="header.column.getCanSort()"
                                type="button"
                                variant="ghost"
                                size="sm"
                                @click="header.column.toggleSorting()"
                            >
                                <FlexRender
                                    :render="header.column.columnDef.header"
                                    :props="header.getContext()"
                                />
                                <ArrowUp
                                    v-if="header.column.getIsSorted() === 'asc'"
                                    aria-hidden="true"
                                />
                                <ArrowDown
                                    v-else-if="
                                        header.column.getIsSorted() === 'desc'
                                    "
                                    aria-hidden="true"
                                />
                                <ArrowDownUp v-else aria-hidden="true" />
                            </Button>
                            <FlexRender
                                v-else
                                :render="header.column.columnDef.header"
                                :props="header.getContext()"
                            />
                        </template>
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                <TableRow v-for="row in table.getRowModel().rows" :key="row.id">
                    <TableCell
                        v-for="cell in row.getVisibleCells()"
                        :key="cell.id"
                    >
                        <FlexRender
                            :render="cell.column.columnDef.cell"
                            :props="cell.getContext()"
                        />
                    </TableCell>
                </TableRow>
                <TableRow v-if="!table.getRowModel().rows.length">
                    <TableCell
                        :colspan="table.getVisibleLeafColumns().length"
                        class="py-6 text-center text-muted-foreground"
                    >
                        {{ t('design.table.empty') }}
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>
    </section>
</template>
