if (window.gsap && window.ScrollTrigger) {
    gsap.registerPlugin(ScrollTrigger);
    gsap.matchMedia().add('(prefers-reduced-motion: no-preference)', () => {
        gsap.from('.dispatch-copy > *', {y: 12, stagger: .07, duration: .48});
        gsap.to('#letter', {
            y: 240, ease: 'none',
            scrollTrigger: {trigger: '.letter-art', start: 'top 18%', end: 'bottom 42%', scrub: .3}
        });
        gsap.from('.workflow li', {
            scrollTrigger: {trigger: '.workflow', start: 'top 84%', once: true},
            y: 18, stagger: .09, duration: .5
        });
    });
}