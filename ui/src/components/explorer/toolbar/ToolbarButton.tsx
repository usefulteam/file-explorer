import type { LucideIcon } from "@lucide/solid";
import { dynamicComponent, Show } from "solid-js";

interface ToolbarButtonProps {
	icon: LucideIcon;
	/** Extra classes for the icon (e.g. a color). */
	iconClass?: string;
	label?: string;
	onClick?: () => void;
	disabled?: boolean;
	active?: boolean;
	hideLabelMobile?: boolean;
	title?: string;
	danger?: boolean;
}

export default function ToolbarButton(props: ToolbarButtonProps) {
	const Icon = dynamicComponent(() => props.icon);
	return (
		<button
			type="button"
			data-component="ToolbarButton"
			onClick={() => props.onClick?.()}
			disabled={props.disabled}
			title={props.title ?? props.label}
			class={`flex items-center gap-2 rounded-md px-2.5 py-1.5 text-xs font-medium transition-colors md:text-sm ${
				props.active
					? "bg-item-selected font-semibold text-accent shadow-xs"
					: "text-primary hover:bg-item-hover"
			} ${props.disabled ? "cursor-not-allowed opacity-30" : "active:scale-95"} ${
				props.danger && !props.disabled
					? "text-red-500 hover:bg-red-500/10"
					: ""
			}`}
		>
			<Icon
				class={`h-4 w-4 shrink-0 md:h-4.5 md:w-4.5 ${props.iconClass ?? ""}`}
			/>
			<Show when={props.label}>
				<span class={props.hideLabelMobile ? "hidden md:inline" : "inline"}>
					{props.label}
				</span>
			</Show>
		</button>
	);
}
