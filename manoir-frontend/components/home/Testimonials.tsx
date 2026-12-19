import { Star } from "lucide-react";
import Reveal from "@/components/ui/Reveal";

type Testimonial = {
  name: string;
  location: string;
  rating: number;
  quote: string;
};

const testimonials: Testimonial[] = [
  {
    name: "Thomas Régnier",
    location: "Paris, France",
    rating: 5,
    quote:
      "Entre deux rendez-vous, Le Manoir a été mon refuge. Un appartement impeccable, une kitchenette qui change tout et un silence rare en plein Cotonou. Je n'y logerai plus autrement."
  },
  {
    name: "Fatima & Ismaël B.",
    location: "Cotonou, Bénin",
    rating: 5,
    quote:
      "Nous cherchions une parenthèse à deux, nous avons trouvé bien plus. La lumière chaude, le bois, l'intimité des lieux… Deux nuits qui ont eu le goût d'un véritable voyage."
  },
  {
    name: "Chimène Ahouansou",
    location: "Cotonou, Bénin",
    rating: 5,
    quote:
      "À quelques minutes de chez moi et pourtant à mille lieues du tumulte. L'accueil est d'une élégance discrète et tout est pensé dans le détail. Mon adresse pour souffler."
  },
  {
    name: "Kwame Mensah",
    location: "Accra, Ghana",
    rating: 4,
    quote:
      "Je séjourne au Manoir à chacun de mes passages à Cotonou. Autonomie totale, cadre sécurisé et un confort constant : un lieu sur lequel on peut compter."
  }
];

export default function Testimonials() {
  return (
    <section
      id="temoignages"
      className="border-t border-gold/15 px-4 py-20 sm:px-6 md:px-10 md:py-28"
    >
      <div className="mx-auto max-w-7xl">
        <Reveal>
          <h2 className="font-display text-[clamp(2rem,4.4vw,3.5rem)] font-semibold leading-[1.05] tracking-[-0.03em]">
            Paroles d&apos;hôtes
          </h2>
        </Reveal>

        <div className="mt-12 grid gap-x-16 gap-y-12 md:grid-cols-2">
          {testimonials.map((testimonial) => (
            <figure
              key={testimonial.name}
              className="flex flex-col justify-between border-t border-gold/25 pt-6"
            >
              <blockquote className="text-lg leading-8 text-cream/90">
                «&nbsp;{testimonial.quote}&nbsp;»
              </blockquote>
              <figcaption className="mt-6 flex flex-wrap items-center justify-between gap-3 text-[15px]">
                <p>
                  <span className="font-semibold">{testimonial.name}</span>
                  <span className="text-cream/70">, {testimonial.location}</span>
                </p>
                <span
                  role="img"
                  className="flex items-center gap-1"
                  aria-label={`Note ${testimonial.rating} sur 5`}
                >
                  {Array.from({ length: 5 }).map((_, starIndex) => (
                    <Star
                      key={starIndex}
                      size={15}
                      aria-hidden
                      className={
                        starIndex < testimonial.rating
                          ? "fill-current text-gold-light"
                          : "text-cream/40"
                      }
                    />
                  ))}
                </span>
              </figcaption>
            </figure>
          ))}
        </div>
      </div>
    </section>
  );
}
