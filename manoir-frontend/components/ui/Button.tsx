import { cn } from "@/lib/utils";

interface ButtonProps extends React.ButtonHTMLAttributes<HTMLButtonElement> {
  variant?: "primary" | "secondary" | "ghost" | "outline";
  size?: "default" | "sm" | "lg";
}

export function Button({
  className,
  variant = "primary",
  size = "default",
  children,
  ...props
}: ButtonProps) {
  return (
    <button
      className={cn(
        "inline-flex items-center justify-center gap-2 rounded-full font-semibold transition-colors",
        "focus:outline-none focus:ring-2 focus:ring-gold/40 focus:ring-offset-2 focus:ring-offset-night",
        {
          "bg-gold text-night hover:brightness-105": variant === "primary",
          "glass-warm text-cream hover:border-gold/50": variant === "secondary",
          "bg-transparent text-cream hover:bg-white/10": variant === "ghost",
          "border border-gold/40 text-cream hover:border-gold hover:bg-gold/10":
            variant === "outline"
        },
        {
          "h-10 px-5 text-xs": size === "sm",
          "h-12 px-7 text-xs": size === "default",
          "h-14 px-9 text-sm": size === "lg"
        },
        className
      )}
      {...props}
    >
      {children}
    </button>
  );
}
