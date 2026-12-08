/**
 * @file
 * Slash commands in Site Agent's chat.
 *
 * Typing "/" in the message field opens a menu of commands. A command runs
 * here and is never sent to the model, nor is a lone "/word" that is no
 * command, most likely a typo; any other message goes to the chat as usual. Site Agent has no API for this, so the script listens on the
 * chat element in the capture phase, ahead of the chat's own listeners, and
 * uses the chat object on it (element.siteAgentChat). Recheck it after a
 * Site Agent update.
 */

((Drupal, drupalSettings, once) => {
  /**
   * The command menu of one chat.
   */
  class Commands {
    /**
     * Adds the menu to a chat.
     *
     * @param {HTMLElement} element
     *   The chat element.
     * @param {Array<{name: string, description: string, url: ?string}>} commands
     *   The commands the user may run.
     */
    constructor(element, commands) {
      this.chat = element.siteAgentChat;
      this.commands = commands;
      this.input = this.chat.input;
      this.matches = [];
      this.active = 0;
      this.unknown = false;
      this.running = false;

      this.menu = document.createElement("div");
      this.menu.className = "site-agent-composer__popover aim-commands";
      this.menu.id = "aim-commands";
      this.menu.setAttribute("role", "listbox");
      this.menu.setAttribute("aria-label", Drupal.t("Commands"));
      this.menu.hidden = true;
      this.input.parentElement.append(this.menu);
      this.input.setAttribute("aria-controls", this.menu.id);
      this.input.setAttribute("aria-autocomplete", "list");

      this.input.addEventListener("input", () => this.update());
      this.input.addEventListener("blur", () => this.close());
      // Keeps the focus in the field, so its blur doesn't close the menu
      // before the click.
      this.menu.addEventListener("mousedown", (event) =>
        event.preventDefault(),
      );
      this.menu.addEventListener("click", (event) => {
        const option = event.target.closest('[role="option"]');
        if (option && option.dataset.index) {
          this.run(this.matches[Number(option.dataset.index)]);
        }
      });
      element.addEventListener("keydown", (event) => this.onKey(event), true);
      element.addEventListener("submit", (event) => this.onSubmit(event), true);
    }

    /**
     * Shows the commands that start with what is typed, or closes the menu.
     *
     * A "/word" no command starts with gets a line saying so.
     */
    update() {
      const typed = this.input.value.match(/^\/([a-z]*)$/i);
      this.matches = typed
        ? this.commands.filter((command) =>
            command.name.startsWith(typed[1].toLowerCase()),
          )
        : [];
      this.unknown = !this.matches.length && this.isUnknown();
      this.active = 0;
      this.render();
    }

    /**
     * Closes the menu.
     */
    close() {
      this.matches = [];
      this.unknown = false;
      this.render();
    }

    /**
     * Whether the field holds only a "/word" that is no command.
     *
     * A path with a second slash, or more words, is an ordinary message.
     *
     * @return {boolean}
     *   TRUE if it does.
     */
    isUnknown() {
      return /^\/[\w-]*$/.test(this.input.value.trim()) && !this.current();
    }

    /**
     * Says there is no such command, leaving the text to be corrected.
     */
    refuse() {
      this.unknown = true;
      this.render();
      Drupal.announce(Drupal.t("No such command"), "assertive");
    }

    /**
     * Draws the menu.
     */
    render() {
      this.menu.replaceChildren(
        ...this.matches.map((command, index) => {
          const option = document.createElement("div");
          option.className = "site-agent-composer__item";
          option.id = `aim-command-${command.name}`;
          option.dataset.index = String(index);
          option.setAttribute("role", "option");
          option.setAttribute("aria-selected", String(index === this.active));
          const name = document.createElement("span");
          name.className = "aim-commands__name";
          name.textContent = `/${command.name}`;
          const description = document.createElement("span");
          description.className = "aim-commands__description";
          description.textContent = command.description;
          option.append(name, description);
          return option;
        }),
      );
      if (this.unknown) {
        const note = document.createElement("div");
        note.className = "site-agent-composer__item aim-commands__unknown";
        note.setAttribute("role", "option");
        note.setAttribute("aria-disabled", "true");
        note.setAttribute("aria-selected", "false");
        note.textContent = Drupal.t("No such command");
        this.menu.append(note);
      }
      this.menu.hidden = !this.matches.length && !this.unknown;
      if (this.matches.length) {
        this.input.setAttribute(
          "aria-activedescendant",
          `aim-command-${this.matches[this.active].name}`,
        );
      } else {
        this.input.removeAttribute("aria-activedescendant");
      }
    }

    /**
     * Gets the command to run for what is in the field.
     *
     * @return {Object|undefined}
     *   The command chosen in the menu, or else the one typed in full.
     */
    current() {
      const typed = this.input.value.trim().toLowerCase();
      return (
        this.matches[this.active] ||
        this.commands.find((command) => typed === `/${command.name}`)
      );
    }

    /**
     * Handles a key in the message field before the chat does.
     *
     * @param {KeyboardEvent} event
     *   The event.
     */
    onKey(event) {
      if (event.target !== this.input || event.isComposing) {
        return;
      }
      const open = this.matches.length > 0;
      if (event.key === "Enter" && !event.shiftKey) {
        const command = this.current();
        if (command) {
          this.run(command);
        } else if (this.isUnknown()) {
          this.refuse();
        } else {
          return;
        }
      } else if (
        open &&
        (event.key === "ArrowDown" || event.key === "ArrowUp")
      ) {
        const step = event.key === "ArrowDown" ? 1 : -1;
        this.active =
          (this.active + step + this.matches.length) % this.matches.length;
        this.render();
      } else if (!this.menu.hidden && event.key === "Escape") {
        this.close();
      } else {
        return;
      }
      event.preventDefault();
      event.stopPropagation();
    }

    /**
     * Runs or refuses a command sent with the Send button.
     *
     * @param {SubmitEvent} event
     *   The event.
     */
    onSubmit(event) {
      if (event.target !== this.chat.form) {
        return;
      }
      const command = this.current();
      if (command) {
        this.run(command);
      } else if (this.isUnknown()) {
        this.refuse();
      } else {
        return;
      }
      event.preventDefault();
      event.stopPropagation();
    }

    /**
     * Runs a command, unless the chat or another command is busy.
     *
     * @param {Object} command
     *   The command.
     */
    run(command) {
      if (this.chat.busy || this.running) {
        return;
      }
      this.input.value = "";
      // The chat resizes the field and updates its Send button on input.
      this.input.dispatchEvent(new Event("input", { bubbles: true }));
      if (command.url) {
        this.addCard(command.url);
      } else if (command.name === "clear") {
        // The chat's own "New chat".
        this.chat.newLink.click();
      }
    }

    /**
     * Adds the card a command's URL returns to the conversation.
     *
     * @param {string} url
     *   The URL.
     */
    addCard(url) {
      const { thread } = this.chat;
      this.running = true;
      fetch(url, {
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      })
        .then((response) => {
          if (!response.ok) {
            throw new Error(String(response.status));
          }
          return response.json();
        })
        .then(({ html }) => {
          // Not into a chat opened meanwhile.
          if (thread === this.chat.thread) {
            this.showConversation();
            this.chat.addCard(html);
            this.scrollToCard();
          }
        })
        .catch(() => {
          this.showConversation();
          this.chat.addNotice(Drupal.t("The command could not be run."));
        })
        .finally(() => {
          this.running = false;
        });
    }

    /**
     * Scrolls to the top of the card just added, as a list is read from there.
     *
     * The chat scrolls to the end in the next frame; this runs after it.
     */
    scrollToCard() {
      const { scroller, messages } = this.chat;
      const card = messages.lastElementChild;
      window.requestAnimationFrame(() => {
        scroller.scrollTop +=
          card.getBoundingClientRect().top -
          scroller.getBoundingClientRect().top;
      });
    }

    /**
     * Leaves a new chat's centered layout, without starting a thread.
     *
     * A thread per command would fill the history with empty chats. The
     * chat's "New chat" puts the layout back.
     */
    showConversation() {
      this.chat.element.classList.remove("is-empty");
      this.chat.empty.hidden = true;
    }
  }

  /**
   * Adds the commands to Site Agent's chat.
   *
   * @type {object}
   *
   * @prop {Function} attach
   *   Adds the command menu to each chat.
   */
  Drupal.behaviors.aimSiteAgentCommands = {
    attach(context) {
      const { commands } = drupalSettings.aimSiteAgent || {};
      once("aim-commands", "[data-site-agent-chat]", context).forEach(
        (element) => {
          if (commands && element.siteAgentChat) {
            element.aimCommands = new Commands(element, commands);
          }
        },
      );
    },
  };
})(Drupal, drupalSettings, once);
