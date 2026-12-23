import type { JSX } from "@solidjs/web";

interface PropertyRowProps {
	icon: JSX.Element;
	label: string;
	children: JSX.Element;
}

export default function PropertyRow(props: PropertyRowProps) {
	return (
		<div data-component="PropertyRow" class="flex items-start gap-3 text-sm">
			<div class="mt-0.5 text-secondary">{props.icon}</div>
			<div class="min-w-0 flex-1">
				<div class="text-xs text-secondary">{props.label}</div>
				<div class="truncate font-medium text-primary">{props.children}</div>
			</div>
		</div>
	);
}
