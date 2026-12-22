<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({
  product: { type: Object, required: true },
})
const emit = defineEmits(['add-to-cart'])

const selectedVariantId = ref(null)
const variants = computed(() => props.product.variants ?? [])
const selectedVariant = computed(() =>
  variants.value.find((variant) => variant.id === selectedVariantId.value && variant.stock > 0) ?? null,
)
const hasOldPrice = computed(() =>
  selectedVariant.value?.oldPrice > selectedVariant.value?.price,
)
const discount = computed(() => hasOldPrice.value
  ? Math.round((1 - selectedVariant.value.price / selectedVariant.value.oldPrice) * 100)
  : 0,
)

watch(
  [
    () => props.product,
    () => props.product.id,
    () => variants.value.filter((variant) => variant.stock > 0).map((variant) => variant.id),
  ],
  ([product, id, availableIds], [previousProduct, previousId]) => {
    if (product !== previousProduct || id !== previousId || !availableIds.includes(selectedVariantId.value)) {
      selectedVariantId.value = availableIds[0] ?? null
    }
  },
  { immediate: true },
)

function formatPrice(price) {
  return `${new Intl.NumberFormat('ru-RU').format(price).replace(/\s/g, ' ')} сум`
}

function addToCart() {
  if (!selectedVariant.value) return

  emit('add-to-cart', {
    productId: props.product.id,
    variantId: selectedVariant.value.id,
    qty: 1,
  })
}
</script>

<template>
  <article class="w-full overflow-hidden rounded-3xl border border-stone-200 bg-white p-4 text-stone-900 shadow-sm lg:max-w-[380px]">
    <div class="relative flex aspect-square items-center justify-center overflow-hidden rounded-2xl bg-stone-50">
      <img
        :src="product.image"
        :alt="product.name"
        loading="lazy"
        class="h-full w-full object-contain p-6"
      >
      <span
        v-if="discount > 0"
        class="absolute left-3 top-3 rounded-full bg-rose-100 px-3 py-1 text-sm font-semibold text-rose-800"
      >
        −{{ discount }}%
      </span>
    </div>

    <div class="px-1 pb-1 pt-5">
      <p class="text-xs font-semibold uppercase tracking-widest text-stone-500">{{ product.brand }}</p>
      <h2 class="mt-2 text-xl font-semibold leading-snug">{{ product.name }}</h2>

      <fieldset class="mt-5">
        <legend class="mb-2 text-sm font-medium text-stone-600">Объём</legend>
        <div class="flex flex-wrap gap-2">
          <button
            v-for="variant in variants"
            :key="variant.id"
            type="button"
            :disabled="variant.stock <= 0"
            :aria-pressed="selectedVariant?.id === variant.id"
            :aria-label="`${variant.volume}${variant.stock <= 0 ? ', нет в наличии' : ''}`"
            class="rounded-xl border px-4 py-2.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-stone-800 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:border-stone-200 disabled:bg-stone-100 disabled:text-stone-400 disabled:line-through"
            :class="selectedVariant?.id === variant.id
              ? 'border-stone-900 bg-stone-900 text-white enabled:hover:bg-stone-700'
              : 'border-stone-300 bg-white text-stone-700 enabled:hover:border-stone-600 enabled:hover:bg-stone-50'"
            @click="selectedVariantId = variant.id"
          >
            {{ variant.volume }}
          </button>
        </div>
      </fieldset>

      <div class="mt-5 flex min-h-10 flex-wrap items-baseline gap-x-3 gap-y-1" aria-live="polite" aria-atomic="true">
        <template v-if="selectedVariant">
          <span class="text-2xl font-semibold tracking-tight">{{ formatPrice(selectedVariant.price) }}</span>
          <del v-if="hasOldPrice" class="text-sm text-stone-500">
            <span class="sr-only">Старая цена: </span>{{ formatPrice(selectedVariant.oldPrice) }}
          </del>
        </template>
        <span v-else class="text-sm text-stone-500">Нет доступных вариантов</span>
      </div>

      <button
        type="button"
        :disabled="!selectedVariant"
        class="mt-4 w-full rounded-xl bg-stone-900 px-5 py-3.5 text-sm font-semibold text-white transition-colors enabled:hover:bg-stone-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-stone-800 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:bg-stone-200 disabled:text-stone-500"
        @click="addToCart"
      >
        {{ selectedVariant ? 'В корзину' : 'Нет в наличии' }}
      </button>
    </div>
  </article>
</template>
