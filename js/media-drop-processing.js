/**
 * @file
 * Partial (AJAX) updates for deferred media processing on the Manage page.
 *
 * - Per-media chips (launch / relaunch / re-encode a video) run the
 *   treatment server-side for that one media and update only its item
 *   (framing class + chip removal) and the permanent header counts.
 * - The header form drains the deferred-processing queue through its
 *   worker (like drush queue:run), then re-fetches and replaces the Manage
 *   light table ([data-view-id="media_drop_manage"]) so all thumbnails and
 *   processing badges are up to date. No full page reload.
 *
 * Without JavaScript, the same links/forms fall back to the synchronous
 * controller endpoints (full-page redirect with messenger feedback).
 */

(function (Drupal, once) {
  "use strict";

  function headerText(counts, queueCount) {
    const pending = counts.pending || 0;
    const processing = counts.processing || 0;
    const failed = counts.failed || 0;
    let text = Drupal.t(
      "Traitement différé des médias : @pending en attente, @processing en cours, @failed en échec.",
      {
        "@pending": pending,
        "@processing": processing,
        "@failed": failed,
      }
    );
    if (processing > 0) {
      text += " " + Drupal.t("Un traitement est déjà en cours.");
    }
    else if (pending + failed === 0 && !(queueCount > 0)) {
      text += " " + Drupal.t("Aucun média en attente.");
    }
    if (queueCount > 0) {
      text += " " + Drupal.formatPlural(
        queueCount,
        "1 élément en file d’attente.",
        "@count éléments en file d’attente."
      );
    }
    return text;
  }

  function updateHeader($header, counts, queueCount) {
    queueCount = queueCount || 0;
    const $text = $header.querySelector(".media-drop-processing-text");
    if ($text) {
      $text.textContent = headerText(counts, queueCount);
    }
    const $submit = $header.querySelector('input[type="submit"].form-submit, button[type="submit"]');
    if ($submit) {
      const waiting = (counts.pending || 0) + (counts.failed || 0) + queueCount;
      $submit.disabled = (counts.processing || 0) > 0 || waiting === 0;
    }
  }

  function refreshHeader($header) {
    const url = $header.dataset.processingStatusUrl;
    if (!url) {
      return Promise.resolve();
    }
    return fetch(url, {
      headers: { Accept: "application/json" },
      credentials: "same-origin",
    })
      .then((response) => response.json())
      .then((data) => {
        if (data.counts) {
          updateHeader($header, data.counts, data.queue_count || 0);
        }
      })
      .catch(() => {});
  }

  /**
   * Replaces the whole Manage light table with a freshly rendered copy of
   * the current page so every thumbnail/title/processing badge reflects the
   * queue work (and newly generated video thumbnails/pHash frames). The
   * permanent header lives inside that grid: its result line is restored
   * and Drupal behaviors are reattached to the replacement nodes.
   */
  function refreshManageView(resultText) {
    const current = document.querySelector('[data-view-id="media_drop_manage"]');
    if (!current) {
      return Promise.resolve();
    }
    return fetch(window.location.href, {
      headers: { Accept: "text/html", "X-Requested-With": "XMLHttpRequest" },
      credentials: "same-origin",
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error("HTTP " + response.status);
        }
        return response.text();
      })
      .then((html) => {
        const doc = new DOMParser().parseFromString(html, "text/html");
        const fresh = doc.querySelector('[data-view-id="media_drop_manage"]');
        if (!fresh) {
          return;
        }
        const imported = document.importNode(fresh, true);
        const freshResult = imported.querySelector(".media-drop-processing-result");
        if (freshResult && resultText) {
          freshResult.textContent = resultText;
        }
        const live = document.querySelector('[data-view-id="media_drop_manage"]');
        if (!live) {
          return;
        }
        live.replaceWith(imported);
        if (window.Drupal && Drupal.attachBehaviors) {
          Drupal.attachBehaviors(imported, window.drupalSettings || {});
        }
      })
      .catch(() => {});
  }

  Drupal.behaviors.mediaDropProcessing = {
    attach: function (context) {
      const headers = once(
        "media-drop-processing-header",
        ".media-drop-processing-status",
        context
      );

      headers.forEach(function ($header) {
        const form = $header.querySelector("form");
        const $result = $header.querySelector(".media-drop-processing-result");
        if (!form) {
          return;
        }
        form.addEventListener("submit", function (event) {
          event.preventDefault();
          const $submit = form.querySelector('input[type="submit"].form-submit, button[type="submit"]');
          const originalLabel = $submit ? $submit.value : "";
          if ($submit) {
            $submit.disabled = true;
            $submit.value = Drupal.t("Traitement en cours…");
          }
          if ($result) {
            $result.textContent = "";
          }
          const body = new FormData(form);
          body.set("token", $header.dataset.processingToken || "");
          fetch($header.dataset.processingAjaxUrl, {
            method: "POST",
            body: body,
            headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            credentials: "same-origin",
          })
            .then((response) => response.json())
            .then((data) => {
              const queueCount = data.queue_count || 0;
              if (data.counts) {
                updateHeader($header, data.counts, queueCount);
              }
              const resultText = $result
                ? Drupal.t(
                    "@processed traité(s), @failed en échec, @remaining restant(s) dans la file.",
                    {
                      "@processed": data.processed || 0,
                      "@failed": data.failed || 0,
                      "@remaining": data.remaining || 0,
                    }
                  )
                : "";
              if ($result) {
                $result.textContent = resultText;
              }
              if ($submit) {
                $submit.value = originalLabel;
                const counts = data.counts || {};
                $submit.disabled =
                  (counts.processing || 0) > 0 ||
                  ((counts.pending || 0) + (counts.failed || 0) + queueCount) === 0;
              }
              if (window.Drupal && Drupal.announce) {
                Drupal.announce(resultText);
              }
              if ((data.processed || 0) > 0 || (data.failed || 0) > 0) {
                refreshManageView(resultText);
              }
            })
            .catch(function () {
              if ($submit) {
                $submit.disabled = false;
                $submit.value = originalLabel;
              }
              if ($result) {
                $result.textContent = Drupal.t("Erreur pendant le traitement (voir les logs).");
              }
            });
        });
      });

      const links = once(
        "media-drop-processing-run-one",
        "a.media-processing-relaunch, a.media-processing-reencode",
        context
      );

      links.forEach(function (link) {
        link.addEventListener("click", function (event) {
          event.preventDefault();
          const $item = link.closest(".media-light-table-media-item");
          const originalText = link.textContent;
          link.classList.add("is-running");
          link.textContent = Drupal.t("Traitement en cours…");
          fetch(link.href, {
            headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            credentials: "same-origin",
          })
            .then((response) => response.json())
            .then((data) => {
              if ($item) {
                $item.classList.remove(
                  "media-processing--pending",
                  "media-processing--processing",
                  "media-processing--failed"
                );
                if (data.status === "ready") {
                  // Plain enrichment done: drop the launch chip, keep a
                  // possible re-encode chip. Re-encode done: drop both.
                  link.remove();
                  if (data.reencode) {
                    const sibling = $item.querySelector("a.media-processing-relaunch:not(.media-processing-reencode)");
                    if (sibling) {
                      sibling.remove();
                    }
                  }
                }
                else if (data.status === "failed") {
                  $item.classList.add("media-processing--failed");
                  link.classList.remove("is-running");
                  link.textContent = Drupal.t("Relancer le traitement");
                }
                else {
                  $item.classList.add("media-processing--" + data.status);
                  link.classList.remove("is-running");
                  link.textContent = originalText;
                }
              }
              headers.forEach(function ($header) {
                refreshHeader($header);
              });
            })
            .catch(function () {
              link.classList.remove("is-running");
              link.textContent = originalText;
            });
        });
      });
    },
  };
})(Drupal, once);
