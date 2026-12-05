import * as React from "react";
import { Slot } from "@radix-ui/react-slot";
import { cva, type VariantProps } from "class-variance-authority";
import { clsx, type ClassValue } from "clsx";
import { twMerge } from "tailwind-merge";

const cn = (...values: ClassValue[]) => twMerge(clsx(values));
const buttonVariants = cva("button inline-flex items-center justify-center", {
    variants: {
        variant: {
            default: "button-primary",
            outline: "button-outline",
            ghost: "button-ghost",
            destructive: "button-destructive",
        },
    },
    defaultVariants: { variant: "default" },
});
export interface ButtonProps
    extends React.ButtonHTMLAttributes<HTMLButtonElement>,
        VariantProps<typeof buttonVariants> {
    asChild?: boolean;
}
export const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
    ({ className, variant, asChild = false, ...props }, ref) => {
        const Comp = asChild ? Slot : "button";
        return (
            <Comp
                className={cn(buttonVariants({ variant }), className)}
                ref={ref}
                {...props}
            />
        );
    },
);
Button.displayName = "Button";
