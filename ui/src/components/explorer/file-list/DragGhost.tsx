import { FileType } from "~/types/explorer";
import FileIcon from "../FileIcon";

interface DragGhostProps {
	count: number;
	position: { x: number; y: number };
}

export default function DragGhost(props: DragGhostProps) {
	return (
		<div
			data-component="DragGhost"
			class="pointer-events-none fixed z-100 flex w-30 flex-col items-center justify-center rounded-lg border border-accent bg-main p-2 shadow-xl"
			style={{
				left: `${props.position.x + 15}px`,
				top: `${props.position.y + 15}px`,
			}}
		>
			<FileIcon type={FileType.UNKNOWN} class="mb-1 h-8 w-8" />
			<div class="rounded-full bg-item-selected px-2 py-0.5 text-xs font-semibold text-accent">
				{props.count}
			</div>
		</div>
	);
}
