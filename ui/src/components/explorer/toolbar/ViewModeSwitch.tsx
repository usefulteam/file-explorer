import type { LucideIcon } from "@lucide/solid";
import { AlignJustify, LayoutGrid, List } from "@lucide/solid";
import { For } from "solid-js";
import type { ViewMode } from "~/types/explorer";
import { __ } from "~/services/i18n";

export const VIEW_MODES: { mode: ViewMode; label: string; icon: LucideIcon }[] =
	[
		{ mode: "grid", label: __("Grid"), icon: LayoutGrid },
		{ mode: "list", label: __("List"), icon: List },
		{ mode: "details", label: __("Details"), icon: AlignJustify },
	];

interface ViewModeSwitchProps {
	viewMode: ViewMode;
	onViewModeChange: (mode: ViewMode) => void;
}

export default function ViewModeSwitch(props: ViewModeSwitchProps) {
	return (
		<div
			data-component="ViewModeSwitch"
			class="flex items-center gap-0.5 rounded-lg border border-base-border/60 bg-address p-0.5"
		>
			<For each={VIEW_MODES}>
				{({ mode, label, icon: Icon }) => (
					<button
						type="button"
						onClick={() => props.onViewModeChange(mode)}
						class={`flex items-center justify-center rounded-md p-1.5 transition-all ${
							props.viewMode === mode
								? "bg-main font-semibold text-accent shadow-xs"
								: "text-secondary hover:bg-item-hover hover:text-primary"
						}`}
						title={label}
					>
						<Icon class="h-4 w-4" />
					</button>
				)}
			</For>
		</div>
	);
}
