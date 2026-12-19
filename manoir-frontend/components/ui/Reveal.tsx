"use client";

import { motion, type HTMLMotionProps } from "framer-motion";
import type { ReactNode } from "react";

type RevealProps = {
  children: ReactNode;
  className?: string;
} & Omit<HTMLMotionProps<"div">, "children">;

/**
 * Légère montée à l'apparition. Le contenu reste toujours visible, même si le
 * script ne s'exécute pas ; le mouvement est coupé si le visiteur a demandé
 * moins d'animations (MotionConfig, dans MotionProvider).
 */
export default function Reveal({ children, className, ...rest }: RevealProps) {
  return (
    <motion.div
      initial={{ y: 16 }}
      whileInView={{ y: 0 }}
      viewport={{ once: true, margin: "-8%" }}
      transition={{ duration: 0.6, ease: [0.22, 1, 0.36, 1] }}
      className={className}
      {...rest}
    >
      {children}
    </motion.div>
  );
}
