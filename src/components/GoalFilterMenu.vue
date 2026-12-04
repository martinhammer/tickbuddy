<script setup lang="ts">
import { computed } from 'vue'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionRadio from '@nextcloud/vue/components/NcActionRadio'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { GOAL_FILTER_ICONS, GOAL_FILTER_LABELS, GOAL_FILTERS } from '../goalFilter.ts'
import { goalFilter } from '../preferences.ts'
import type { GoalFilter } from '../types.ts'

// The Goal filter button on Today and in the Journal, right after the eye: one
// saved value per device class, shared by both, as Editable days. Its icon
// follows the value, as the eye's and the lock's do.

const emit = defineEmits<{
	changed: []
}>()

const label = computed(() => `Goal filter: ${GOAL_FILTER_LABELS[goalFilter.value]}`)

function select(value: string | number): void {
	goalFilter.value = value as GoalFilter
	emit('changed')
}
</script>

<template>
	<NcActions :aria-label="label" :title="label">
		<template #icon>
			<NcIconSvgWrapper :path="GOAL_FILTER_ICONS[goalFilter]"
				:class="goalFilter === 'neededToday' && $style.needed" />
		</template>
		<NcActionCaption name="Goal filter" />
		<NcActionRadio v-for="option in GOAL_FILTERS"
			:key="option"
			name="tickbuddy-goal-filter"
			:value="option"
			:model-value="goalFilter"
			@update:model-value="select">
			{{ GOAL_FILTER_LABELS[option] }}
		</NcActionRadio>
	</NcActions>
</template>

<style module>
/* The colour of "needed today" on Today and in the widget */
.needed {
	color: var(--color-primary-element);
}
</style>
