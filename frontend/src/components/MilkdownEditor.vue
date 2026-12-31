<template>
  <div>
    <MilkdownProvider>
      <MilkdownInner :model-value="modelValue" :placeholder="placeholder" @update:model-value="emit('update:modelValue', $event)"
                     @change="emit('change', $event)" />
    </MilkdownProvider>
  </div>
</template>

<script setup>
import { MilkdownProvider } from '@milkdown/vue'
import MilkdownInner from './MilkdownInner.vue'

defineProps({
    modelValue: {
        type: String,
        default: ''
    },
    placeholder: {
        type: String,
        default: 'Start writing...'
    }
})

const emit = defineEmits(['update:modelValue', 'change'])
</script>

<style scoped>
:deep(.milkdown) {
    min-height: 200px;
    width: 100%;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 4px;
    padding: 12px;
    background: transparent;
}

:deep(.milkdown:focus-within) {
    border-color: rgb(var(--v-theme-primary));
    border-width: 2px;
}

:deep(.milkdown .editor) {
    padding: 0;
    min-height: 180px;
    outline: none;
}

/* Match MarkdownRenderer's text, so writing looks like the published page */
:deep(.milkdown) {
    --crepe-font-default: 'Roboto', sans-serif;
    --crepe-font-title: 'Roboto', sans-serif;
    letter-spacing: normal;
}

:deep(.milkdown .ProseMirror) {
    color: #374151;
}

:deep(.milkdown .ProseMirror p) {
    line-height: 1.75;
    margin: 0 0 1.25rem 0;
    padding: 0;
}

:deep(.milkdown .ProseMirror p:last-child) {
    margin-bottom: 0;
}

/* MarkdownRenderer drops empty paragraphs, so collapse them here too. The one
   holding the cursor (.crepe-placeholder) stays open to type in, as does the last. */
:deep(.milkdown .ProseMirror > p:not(.crepe-placeholder, :last-child):has(> br.ProseMirror-trailingBreak:only-child)) {
    height: 0;
    margin: 0;
    overflow: hidden;
}

:deep(.ProseMirror) {
    outline: none;
}

:deep(.ProseMirror p.is-editor-empty:first-child::before) {
    content: attr(data-placeholder);
    float: left;
    color: rgba(var(--v-theme-on-surface), 0.5);
    pointer-events: none;
    height: 0;
}
</style>
