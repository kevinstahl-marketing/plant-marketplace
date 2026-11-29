(function (Drupal, once) {
  "use strict";

  Drupal.behaviors.marketplaceHeader = {
    attach(context) {
      once("marketplace-header", ".site-header-area", context).forEach(
        (header) => {
          const toggle = header.querySelector(".site-header__menu-toggle");

          const navigation = header.querySelector("#marketplace-navigation");

          if (!toggle || !navigation) {
            return;
          }

          function setOpen(open) {
            header.classList.toggle("is-menu-open", open);
            toggle.setAttribute("aria-expanded", String(open));
            toggle.setAttribute(
              "aria-label",
              open ? "Close navigation" : "Open navigation",
            );
          }

          const siteHeader = header.querySelector(".site-header");

          let lastY = Math.max(0, window.scrollY);

          const updateHeader = () => {
            const currentY = Math.max(0, window.scrollY);
            const delta = currentY - lastY;

            siteHeader.classList.toggle(
              "is-scrolled",
              currentY > 20,
            );

            if (
              currentY <= 20 ||
              header.classList.contains("is-menu-open") ||
              header.contains(document.activeElement)
            ) {
              header.classList.remove("is-scroll-hidden");
              lastY = currentY;
              return;
            }

            if (Math.abs(delta) < 8) {
              return;
            }

            header.classList.toggle(
              "is-scroll-hidden",
              delta > 0 && currentY > header.offsetHeight,
            );

            lastY = currentY;
          };

          header.addEventListener("focusin", () => {
            header.classList.remove("is-scroll-hidden");
          });

          updateHeader();

          window.addEventListener("scroll", updateHeader, {
            passive: true,
          });

          toggle.addEventListener("click", () => {
            setOpen(toggle.getAttribute("aria-expanded") !== "true");
          });

          document.addEventListener("keydown", (event) => {
            if (
              event.key === "Escape" &&
              header.classList.contains("is-menu-open")
            ) {
              setOpen(false);
              toggle.focus();
            }
          });

          document.addEventListener("click", (event) => {
            if (!header.contains(event.target)) {
              setOpen(false);
            }
          });
        },
      );
    },
  };
})(Drupal, once);
