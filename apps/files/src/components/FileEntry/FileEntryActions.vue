<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<td
		class="files-list__row-actions"
		data-cy-files-list-row-actions>
		<!-- Render actions -->
		<CustomElementRender
			v-for="action in enabledRenderActions"
			:key="action.id"
			:class="'files-list__row-action-' + action.id"
			:activeFolder="activeStore.activeFolder"
			:activeView="activeStore.activeView"
			:render="action.renderInline"
			:source="source"
			class="files-list__row-action--inline" />

		<!-- Menu actions -->
		<NcActions
			ref="actionsMenu"
			:boundariesElement="getBoundariesElement"
			:container="getBoundariesElement"
			:forceName="true"
			variant="tertiary"
			:forceMenu="enabledInlineActions.length === 0 /* forceMenu only if no inline actions */"
			:inline="enabledInlineActions.length"
			:open="openedMenu"
			@open="openedMenu = true"
			@close="onMenuClose"
			@closed="onMenuClosed">
			<!-- Non-destructive actions list -->
			<!-- Please keep this block in sync with the destructive actions block below -->
			<NcActionButton
				v-for="action, index in renderedNonDestructiveActions"
				:key="action.id"
				:ref="`action-${action.id}`"
				class="files-list__row-action files-list__action-menu-item"
				:class="{
					[`files-list__row-action-${action.id}`]: true,
					'files-list__row-action--inline': index < enabledInlineActions.length,
					'files-list__row-action--menu': isValidMenu(action),
				}"
				:closeAfterClick="!isValidMenu(action)"
				:data-cy-files-list-row-action="action.id"
				:isMenu="isValidMenu(action)"
				:aria-label="action.title?.(actionContext)"
				:title="action.title?.(actionContext)"
				@click="onActionClick(action)">
				<template #icon>
					<NcLoadingIcon v-if="isLoadingAction(action)" />
					<NcIconSvgWrapper
						v-else
						class="files-list__row-action-icon"
						:svg="action.iconSvgInline(actionContext)" />
				</template>
				{{ actionDisplayName(action) }}
			</NcActionButton>

			<!-- Destructive actions list -->
			<template v-if="renderedDestructiveActions.length > 0">
				<NcActionSeparator />
				<NcActionButton
					v-for="action, index in renderedDestructiveActions"
					:key="action.id"
					:ref="`action-${action.id}`"
					class="files-list__row-action files-list__row-action--destructive files-list__action-menu-item"
					:class="{
						[`files-list__row-action-${action.id}`]: true,
						'files-list__row-action--inline': index < enabledInlineActions.length,
						'files-list__row-action--menu': isValidMenu(action),
					}"
					:closeAfterClick="!isValidMenu(action)"
					:data-cy-files-list-row-action="action.id"
					:isMenu="isValidMenu(action)"
					:aria-label="action.title?.(actionContext)"
					:title="action.title?.(actionContext)"
					@click="onActionClick(action)">
					<template #icon>
						<NcLoadingIcon v-if="isLoadingAction(action)" />
						<NcIconSvgWrapper
							v-else
							class="files-list__row-action-icon"
							:svg="action.iconSvgInline(actionContext)" />
					</template>
					{{ actionDisplayName(action) }}
				</NcActionButton>
			</template>

			<!-- Submenu actions list-->
			<template v-if="openedSubmenu && enabledSubmenuActions[openedSubmenu?.id]">
				<!-- Back to top-level button -->
				<NcActionButton class="files-list__row-action-back files-list__action-menu-item" data-cy-files-list-row-action="menu-back" @click="onBackToMenuClick(openedSubmenu)">
					<template #icon>
						<ArrowLeftIcon />
					</template>
					{{ t('files', 'Back') }}
				</NcActionButton>
				<NcActionSeparator />

				<!-- Submenu actions -->
				<NcActionButton
					v-for="action in enabledSubmenuActions[openedSubmenu?.id]"
					:key="action.id"
					:class="`files-list__row-action-${action.id}`"
					class="files-list__row-action--submenu files-list__action-menu-item"
					closeAfterClick
					:data-cy-files-list-row-action="action.id"
					:aria-label="action.title?.(actionContext)"
					:title="action.title?.(actionContext)"
					@click="onActionClick(action)">
					<template #icon>
						<NcLoadingIcon v-if="isLoadingAction(action)" />
						<NcIconSvgWrapper v-else :svg="action.iconSvgInline(actionContext)" />
					</template>
					{{ actionDisplayName(action) }}
				</NcActionButton>
			</template>
		</NcActions>
	</td>
</template>

<script lang="ts">
import type { ActionContextSingle, IFileAction, Node } from '@nextcloud/files'
import type { PropType } from 'vue'

import { DefaultType, NodeStatus } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { useHotKey } from '@nextcloud/vue/composables/useHotKey'
import { defineComponent, inject } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import CustomElementRender from '../CustomElementRender.vue'
import { INLINE_ACTION_WIDTH, reportInlineActionsWidth, useFileListLayout } from '../../composables/useFileListLayout.ts'
import actionsMixins from '../../mixins/actionsMixin.ts'
import { useActiveStore } from '../../store/active.ts'
import { executeAction } from '../../utils/actionUtils.ts'
import { logger } from '../../utils/logger.ts'

export default defineComponent({
	name: 'FileEntryActions',

	components: {
		ArrowLeftIcon,
		CustomElementRender,
		NcActionButton,
		NcActions,
		NcActionSeparator,
		NcIconSvgWrapper,
		NcLoadingIcon,
	},

	mixins: [actionsMixins],

	props: {
		opened: {
			type: Boolean,
			default: false,
		},

		source: {
			type: Object as PropType<Node>,
			required: true,
		},

		gridMode: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['update:opened'],

	setup() {
		// The file list is guaranteed to be  shown with active view - thus we can set the `loaded` flag
		const activeStore = useActiveStore()
		const layout = useFileListLayout()
		const enabledFileActions = inject<IFileAction[]>('enabledFileActions', [])
		return {
			activeStore,
			enabledFileActions,
			layout,
			t,
		}
	},

	data() {
		return {
			resizeObserver: null as ResizeObserver | null,
		}
	},

	computed: {
		isActive() {
			return this.activeStore.activeNode?.source === this.source.source
		},

		isLoading() {
			return this.source.status === NodeStatus.LOADING
		},

		actionContext(): ActionContextSingle {
			return {
				nodes: [this.source],
				view: this.activeStore.activeView!,
				folder: this.activeStore.activeFolder!,
				contents: [],
			}
		},

		// Enabled actions that can be displayed inline
		inlineCapableActions() {
			if (this.gridMode) {
				return []
			}
			return this.enabledFileActions.filter((action) => {
				try {
					return action?.inline?.(this.actionContext) === true
				} catch (error) {
					logger.error('Error while checking if action is inline', { action, error })
					return false
				}
			})
		},

		// Enabled actions that are displayed inline
		enabledInlineActions() {
			if (!this.layout.inlineActions) {
				return []
			}
			return this.inlineCapableActions
		},

		// Enabled action that are displayed inline with a custom render function
		enabledRenderActions() {
			if (!this.layout.inlineActions || this.gridMode) {
				return []
			}
			return this.enabledFileActions.filter((action) => typeof action.renderInline === 'function')
		},

		// Actions shown in the menu
		enabledMenuActions() {
			// If we're in a submenu, only render the inline
			// actions before the filtered submenu
			if (this.openedSubmenu) {
				return this.enabledInlineActions
			}

			const actions = [
				// Showing inline first for the NcActions inline prop
				...this.enabledInlineActions,
				// Then the rest
				...this.enabledFileActions.filter((action) => action.default !== DefaultType.HIDDEN && typeof action.renderInline !== 'function'),
			].filter((value, index, self) => {
				// Then we filter duplicates to prevent inline actions to be shown twice
				return index === self.findIndex((action) => action.id === value.id)
			})

			// Generate list of all top-level actions ids
			const topActionsIds = actions.filter((action) => !action.parent).map((action) => action.id) as string[]

			// Filter actions that are not top-level AND have a valid parent
			return actions.filter((action) => !(action.parent && topActionsIds.includes(action.parent)))
		},

		renderedNonDestructiveActions() {
			return this.enabledMenuActions.filter((action) => !action.destructive)
		},

		renderedDestructiveActions() {
			return this.enabledMenuActions.filter((action) => action.destructive)
		},

		openedMenu: {
			get() {
				return this.opened
			},

			set(value) {
				this.$emit('update:opened', value)
			},
		},

		/**
		 * Making this a function in case the files-list
		 * reference changes in the future. That way we're
		 * sure there is one at the time we call it.
		 */
		getBoundariesElement() {
			return document.querySelector('.app-content > .files-list')
		},
	},

	watch: {
		// Close any submenu when the menu state changes
		openedMenu() {
			this.openedSubmenu = null
		},

		inlineCapableActions() {
			this.reportInlineActionsWidth()
		},
	},

	created() {
		useHotKey('Escape', this.onKeyDown, {
			stop: true,
			prevent: true,
		})

		useHotKey('a', this.onKeyDown, {
			stop: true,
			prevent: true,
		})
	},

	mounted() {
		if (this.gridMode) {
			return
		}
		// Inline rendered actions (e.g. tags) are rendered asynchronously and change the cell size
		this.resizeObserver = new ResizeObserver(() => this.reportInlineActionsWidth())
		this.resizeObserver.observe(this.$el)
		this.reportInlineActionsWidth()
	},

	beforeUnmount() {
		this.resizeObserver?.disconnect()
	},

	methods: {
		/**
		 * Report the width needed by the inline actions of this row to the files list layout
		 */
		reportInlineActionsWidth() {
			if (this.gridMode || !this.$el) {
				return
			}

			const renderActionsWidth = [...this.$el.querySelectorAll<HTMLElement>(':scope > .files-list__row-action--inline')]
				.filter((element) => element.offsetWidth > 0)
				.reduce((total, element) => total + element.offsetWidth + parseFloat(getComputedStyle(element).marginInlineEnd || '0'), 0)

			reportInlineActionsWidth(this.inlineCapableActions.length * INLINE_ACTION_WIDTH + renderActionsWidth)
		},

		actionDisplayName(action: IFileAction) {
			try {
				if ((this.gridMode || (!this.layout.inlineActions && action.inline)) && typeof action.title === 'function') {
					// if an inline action is rendered in the menu for
					// lack of space we use the title first if defined
					const title = action.title(this.actionContext)
					if (title) {
						return title
					}
				}
				return action.displayName(this.actionContext)
			} catch (error) {
				logger.error('Error while getting action display name', { action, error })
				// Not ideal, but better than nothing
				return action.id
			}
		},

		isLoadingAction(action: IFileAction) {
			if (!this.isActive) {
				return false
			}
			return this.activeStore.activeAction?.id === action.id
		},

		async onActionClick(action) {
			// If the action is a submenu, we open it
			if (this.enabledSubmenuActions[action.id]) {
				this.openedSubmenu = action
				return
			}

			// Make sure we set the node as active
			this.activeStore.activeNode = this.source

			// Execute the action
			await executeAction(action, 'menu')
		},

		onKeyDown(event: KeyboardEvent) {
			// Don't react to the event if the file row is not active
			if (!this.isActive) {
				return
			}

			// ESC close the action menu if opened
			if (event.key === 'Escape' && this.openedMenu) {
				this.openedMenu = false
			}

			// Otherwise it's the `a` hotkey: open the action menu
			// (matched by physical key, event.key may differ on non-Latin layouts, e.g. 'ф')
			if (event.key !== 'Escape' && !this.openedMenu) {
				this.openedMenu = true
			}
		},

		onMenuClose() {
			// We reset the submenu state when the menu is closing
			this.openedSubmenu = null
		},

		onMenuClosed() {
			// We reset the actions menu state when the menu is finally closed
			this.openedMenu = false
		},
	},
})
</script>

<style lang="scss">
// A closing file action menu keeps its own copy of the cursor position.
main.app-content[style*="mouse-pos-x"] .v-popper__popper:has(.files-list__action-menu-item),
main.app-content .v-popper__popper[style*="mouse-pos-x"]:has(.files-list__action-menu-item) {
	transform: translate3d(var(--mouse-pos-x), var(--mouse-pos-y), 0px) !important;

	// If the menu is too close to the bottom, its bottom edge is aligned with the cursor
	&[data-popper-placement="top"] {
		transform: translate3d(var(--mouse-pos-x), calc(var(--mouse-pos-y) - 100%), 0px) !important;
	}
	// Hide arrow if floating
	.v-popper__arrow-container {
		display: none;
	}
}
</style>

<style scoped lang="scss">
.files-list__row-action {
	--max-icon-size: calc(var(--default-clickable-area) - 2 * var(--default-grid-baseline));

	// inline icons can have clickable area size so they still fit into the row
	&.files-list__row-action--inline {
		--max-icon-size: var(--default-clickable-area);
	}

	// Some icons exceed the default size so we need to enforce a max width and height
	.files-list__row-action-icon :deep(svg) {
		max-height: var(--max-icon-size) !important;
		max-width: var(--max-icon-size) !important;
	}

	&.files-list__row-action--destructive {
		::deep(button) {
			color: var(--color-text-error) !important;
		}
	}
}

</style>
