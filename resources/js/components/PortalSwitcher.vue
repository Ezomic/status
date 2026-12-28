<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { LayoutGrid, Search } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AppIcon from '@/components/AppIcon.vue';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { portalSections } from '@/lib/portalSections';
import type { PortalSection } from '@/lib/portalSections';

const page = usePage();

const open = ref(false);
const query = ref('');
const list = ref<HTMLElement | null>(null);

const sections = computed(() =>
    portalSections(
        page.props.portalApps ?? [],
        page.props.portalCategories ?? [],
        query.value,
    ),
);

watch(open, (isOpen) => {
    if (isOpen) {
        query.value = '';
    }
});

function sectionLabel(section: PortalSection): string {
    if (section.kind === 'category') {
        return section.label ?? '';
    }

    return section.kind === 'live' ? 'Live' : 'In development';
}

// Typing a name and pressing Enter opens the first match.
function openFirstMatch(): void {
    if (query.value.trim() !== '') {
        list.value?.querySelector<HTMLAnchorElement>('a[href]')?.click();
    }
}

// On a touch screen, focusing the search field would bring up the keyboard
// over the apps.
function onOpenAutoFocus(event: Event): void {
    if (window.matchMedia('(pointer: coarse)').matches) {
        event.preventDefault();
    }
}
</script>

<template>
    <Popover v-model:open="open">
        <TooltipProvider :delay-duration="0">
            <Tooltip>
                <TooltipTrigger as-child>
                    <PopoverTrigger as-child>
                        <Button
                            variant="ghost"
                            size="icon"
                            class="size-8"
                            aria-label="Switch app"
                        >
                            <LayoutGrid class="size-4" />
                        </Button>
                    </PopoverTrigger>
                </TooltipTrigger>
                <TooltipContent>
                    <p>Switch app</p>
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>

        <PopoverContent
            align="end"
            :collision-padding="8"
            aria-label="Your apps"
            class="flex max-h-(--reka-popover-content-available-height) w-[26rem] max-w-[calc(100vw-1rem)] flex-col overflow-hidden p-0"
            data-test="portal-switcher"
            @open-auto-focus="onOpenAutoFocus"
        >
            <label class="flex shrink-0 items-center gap-2 border-b px-3">
                <Search class="size-4 shrink-0 text-muted-foreground" />
                <input
                    v-model="query"
                    type="text"
                    autocomplete="off"
                    class="h-10 w-full bg-transparent text-base outline-none placeholder:text-muted-foreground md:text-sm"
                    placeholder="Search apps"
                    aria-label="Search apps"
                    @keydown.enter.prevent="openFirstMatch"
                />
            </label>

            <p
                v-if="sections.length === 0"
                class="py-8 text-center text-sm text-muted-foreground"
            >
                {{
                    query.trim()
                        ? 'No app with that name.'
                        : 'No other apps available.'
                }}
            </p>

            <div
                v-else
                ref="list"
                class="min-h-0 space-y-3 overflow-y-auto overscroll-contain p-2"
            >
                <section
                    v-for="section in sections"
                    :key="section.key"
                    :aria-label="sectionLabel(section)"
                >
                    <h3
                        class="px-2 py-1 text-xs font-medium text-muted-foreground"
                    >
                        {{ sectionLabel(section) }}
                    </h3>

                    <div class="grid grid-cols-3 gap-1 sm:grid-cols-4">
                        <component
                            :is="app.current ? 'div' : 'a'"
                            v-for="app in section.apps"
                            :key="app.slug"
                            :href="app.current ? undefined : app.launch_url"
                            :aria-current="app.current ? 'page' : undefined"
                            :title="app.current ? 'You are here' : undefined"
                            class="flex min-w-0 flex-col items-center gap-1.5 rounded-md p-2 text-center outline-none"
                            :class="
                                app.current
                                    ? 'cursor-default bg-muted'
                                    : 'hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring'
                            "
                        >
                            <AppIcon
                                :launch-url="app.launch_url"
                                :initials="app.initials"
                                :accent="app.accent"
                            />
                            <span class="w-full truncate text-xs">{{
                                app.name
                            }}</span>
                        </component>
                    </div>
                </section>
            </div>
        </PopoverContent>
    </Popover>
</template>
