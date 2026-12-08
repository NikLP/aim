/**
 * @file
 * The buttons on a fact in Site Agent's chat.
 *
 * Edit opens the fact's stored text in its card and saves the new wording.
 * Trust and Retire, on /review's card, decide a fact waiting for review.
 * All of it goes straight to the server: nothing reaches the model.
 */

((Drupal, once) => {
  let editors = 0;
  let confirms = 0;

  /**
   * Requests JSON, failing with the server's own message when it gives one.
   *
   * @param {string} url
   *   The URL.
   * @param {object} [options]
   *   Options for fetch().
   *
   * @return {Promise<object>}
   *   The response's data.
   */
  async function request(url, options = {}) {
    let message = Drupal.t("The fact could not be reached. Try again.");
    try {
      const response = await fetch(url, {
        credentials: "same-origin",
        ...options,
        headers: { Accept: "application/json", ...options.headers },
      });
      const data = await response.json();
      if (response.ok) {
        return data;
      }
      message = data.error || data.message || message;
    } catch {
      // No connection, or not JSON: the general message says enough.
    }
    throw new Error(message);
  }

  /**
   * Posts JSON with the session's CSRF token.
   *
   * @param {string} url
   *   The URL.
   * @param {object} body
   *   The body.
   *
   * @return {Promise<object>}
   *   The response's data.
   */
  async function post(url, body) {
    const token = await fetch(Drupal.url("session/token"), {
      credentials: "same-origin",
    }).then(
      (response) => response.text(),
      () => "",
    );
    return request(url, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
      body: JSON.stringify(body),
    });
  }

  /**
   * Creates an element.
   *
   * @param {string} tag
   *   The tag name.
   * @param {string} className
   *   The classes.
   * @param {string} [text]
   *   The text.
   *
   * @return {HTMLElement}
   *   The element.
   */
  function create(tag, className, text = "") {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
  }

  /**
   * Shows an error under a fact, in place of the last one.
   *
   * @param {HTMLElement} holder
   *   The fact, or its edit form.
   * @param {string} message
   *   The message, or an empty string to clear it.
   */
  function showError(holder, message) {
    holder.querySelector(".aim-fact__error")?.remove();
    if (message) {
      const error = create("p", "aim-fact__error", message);
      error.setAttribute("role", "alert");
      holder.append(error);
    }
  }

  /**
   * Opens the edit box in a fact, in place of its text and buttons.
   *
   * @param {HTMLElement} chat
   *   The chat element.
   * @param {HTMLElement} fact
   *   The fact.
   * @param {HTMLButtonElement} button
   *   Its Edit button.
   * @param {{text: string, revision: number}} stored
   *   The stored text and its revision.
   */
  function openEditor(chat, fact, button, stored) {
    const url = button.dataset.aimFactEdit;
    const hidden = fact.querySelectorAll(
      "[data-aim-fact-text], [data-aim-fact-actions]",
    );
    editors += 1;
    const form = create("form", "aim-fact__form");
    const label = create("label", "visually-hidden", Drupal.t("Fact text"));
    const field = create("textarea", "form-textarea aim-fact__field");
    field.id = `aim-fact-text-${editors}`;
    field.rows = 3;
    field.required = true;
    field.value = stored.text;
    label.htmlFor = field.id;
    const help = create(
      "p",
      "site-agent-card__description",
      Drupal.t(
        "Correct the wording of the same fact here: the old wording is kept as a revision. If what is true has changed, add a new fact instead and retire this one.",
      ),
    );
    help.id = `${field.id}-help`;
    if (stored.text.includes("[literal:")) {
      help.append(
        ` ${Drupal.t("Keep each [literal:...] as it is: it stands for a value stored elsewhere.")}`,
      );
    }
    field.setAttribute("aria-describedby", help.id);
    const actions = create("div", "site-agent-card__actions");
    const save = create(
      "button",
      "button button--primary button--small",
      Drupal.t("Save"),
    );
    save.type = "submit";
    const cancel = create("button", "button button--small", Drupal.t("Cancel"));
    cancel.type = "button";
    actions.append(save, cancel);
    form.append(label, field, help, actions);

    const close = () => {
      form.remove();
      hidden.forEach((element) => {
        element.hidden = false;
      });
      button.focus();
    };
    const setSaving = (saving) => {
      field.readOnly = saving;
      save.disabled = saving;
      cancel.disabled = saving;
    };
    cancel.addEventListener("click", close);
    form.addEventListener("keydown", (event) => {
      if (event.key === "Escape" && !event.isComposing) {
        // Neither the chat nor the admin navigation should act on it too.
        event.stopPropagation();
        if (!save.disabled) {
          close();
        }
      }
    });
    form.addEventListener("submit", (event) => {
      event.preventDefault();
      if (save.disabled) {
        return;
      }
      showError(form, "");
      setSaving(true);
      post(url, { text: field.value, revision: stored.revision })
        .then(({ text }) => {
          // The fact can be on more than one card.
          chat
            .querySelectorAll(
              `[data-aim-fact="${fact.dataset.aimFact}"] [data-aim-fact-text]`,
            )
            .forEach((element) => {
              element.textContent = text;
            });
          close();
          Drupal.announce(Drupal.t("The fact was saved."));
        })
        .catch((error) => {
          setSaving(false);
          showError(form, error.message);
          field.focus();
        });
    });

    hidden.forEach((element) => {
      element.hidden = true;
    });
    fact.prepend(form);
    field.focus();
  }

  /**
   * Trusts or retires a fact and shows the result in place of its buttons.
   *
   * @param {HTMLElement} chat
   *   The chat element.
   * @param {HTMLElement} fact
   *   The fact.
   * @param {string} url
   *   Where to post the decision.
   * @param {HTMLButtonElement} button
   *   The button pressed, which gets the focus back if it fails.
   *
   * @return {Promise<void>}
   *   Resolves when done, whether it worked or not.
   */
  async function decide(chat, fact, url, button) {
    const buttons = fact.querySelectorAll("button");
    const setDisabled = (disabled) => {
      buttons.forEach((element) => {
        element.disabled = disabled;
      });
    };
    const { aimFactReview: revision } = fact.querySelector(
      "[data-aim-fact-review]",
    ).dataset;
    showError(fact, "");
    setDisabled(true);
    try {
      const { result } = await post(url, { revision: Number(revision) });
      // The fact can be on more than one card.
      chat
        .querySelectorAll(
          `[data-aim-fact="${fact.dataset.aimFact}"] [data-aim-fact-review]`,
        )
        .forEach((actions) => {
          const holder = actions.closest("[data-aim-fact]");
          showError(holder, "");
          holder.querySelector(".aim-fact__confirm")?.remove();
          const note = create("p", "aim-fact__result", result);
          // Takes the focus the button had: Tab goes on to the next fact.
          note.tabIndex = -1;
          actions.replaceWith(note);
        });
      fact.querySelector(".aim-fact__result").focus();
    } catch (error) {
      setDisabled(false);
      showError(fact, error.message);
      button.focus();
    }
  }

  /**
   * Asks before retiring a fact, in place of its buttons.
   *
   * @param {HTMLElement} chat
   *   The chat element.
   * @param {HTMLElement} fact
   *   The fact.
   * @param {HTMLButtonElement} button
   *   Its Retire button.
   */
  function confirmRetire(chat, fact, button) {
    const actions = button.closest("[data-aim-fact-review]");
    confirms += 1;
    const box = create("div", "aim-fact__confirm");
    const question = create(
      "p",
      "site-agent-card__description",
      Drupal.t(
        "Retire this fact? Recall will never return it, and only an AIM administrator can bring it back.",
      ),
    );
    question.id = `aim-fact-confirm-${confirms}`;
    box.setAttribute("role", "group");
    box.setAttribute("aria-labelledby", question.id);
    const choices = create("div", "site-agent-card__actions");
    const retire = create(
      "button",
      "button button--danger button--small",
      Drupal.t("Retire"),
    );
    retire.type = "button";
    const cancel = create("button", "button button--small", Drupal.t("Cancel"));
    cancel.type = "button";
    choices.append(retire, cancel);
    box.append(question, choices);

    const close = () => {
      box.remove();
      showError(fact, "");
      actions.hidden = false;
      button.focus();
    };
    cancel.addEventListener("click", close);
    retire.addEventListener("click", () =>
      decide(chat, fact, button.dataset.aimFactRetire, retire),
    );
    box.addEventListener("keydown", (event) => {
      if (event.key === "Escape") {
        // Neither the chat nor the admin navigation should act on it too.
        event.stopPropagation();
        if (!cancel.disabled) {
          close();
        }
      }
    });

    showError(fact, "");
    actions.hidden = true;
    actions.after(box);
    cancel.focus();
  }

  /**
   * Makes the facts' buttons in Site Agent's chat work.
   *
   * @type {object}
   *
   * @prop {Function} attach
   *   Listens for the buttons on each chat, for cards added later too.
   */
  Drupal.behaviors.aimSiteAgentFacts = {
    attach(context) {
      once("aim-facts", "[data-site-agent-chat]", context).forEach((chat) => {
        chat.addEventListener("click", (event) => {
          const review = event.target.closest(
            "[data-aim-fact-trust], [data-aim-fact-retire]",
          );
          if (review && !review.disabled) {
            const reviewed = review.closest("[data-aim-fact]");
            if (review.dataset.aimFactTrust) {
              decide(chat, reviewed, review.dataset.aimFactTrust, review);
            } else {
              confirmRetire(chat, reviewed, review);
            }
            return;
          }
          const button = event.target.closest("[data-aim-fact-edit]");
          if (!button || button.disabled) {
            return;
          }
          const fact = button.closest("[data-aim-fact]");
          showError(fact, "");
          button.disabled = true;
          request(button.dataset.aimFactEdit)
            .then((stored) => {
              button.disabled = false;
              openEditor(chat, fact, button, stored);
            })
            .catch((error) => {
              button.disabled = false;
              showError(fact, error.message);
            });
        });
      });
    },
  };
})(Drupal, once);
