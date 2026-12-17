import { Controller } from "@hotwired/stimulus";

export default class extends Controller {
    static targets = ["times", "picker", "slots", "slotTemplate", "email", "domainSummary", "domainFallback"];

    connect() {
        if (this.hasEmailTarget) {
            this.refreshDomainSummary();
        }

        // Keep the text field as a fallback when JavaScript is unavailable,
        // or when displaying an invalid submitted value.
        const value = this.timesTarget.value.trim();
        const times = value ? value.split(",").map(time => time.trim()) : [];
        if (times.some(time => !/^([01]\d|2[0-3]):[0-5]\d$/.test(time))) return;
        this.timesTarget.type = "hidden";
        this.pickerTarget.hidden = false;
        this.slotsTarget.replaceChildren();
        (times.length ? times : [""]).forEach(time => this.createSlot(time));
    }

    refreshDomainSummary() {
        const email = this.emailTarget.value.trim();
        const separator = email.lastIndexOf("@");
        const matchesDomain = separator > 0 && email.slice(separator + 1) === this.domainSummaryTarget.dataset.domain;
        this.domainSummaryTarget.hidden = !matchesDomain;
        this.domainFallbackTarget.hidden = matchesDomain;
    }

    createSlot(value = "") {
        const slot = this.slotTemplateTarget.content.firstElementChild.cloneNode(true);
        slot.querySelector("input").value = value;
        this.slotsTarget.append(slot);
        return slot;
    }

    addTime() {
        this.createSlot().querySelector("input").focus();
    }

    removeTime(event) {
        event.currentTarget.closest(".report-preferences__slot").remove();
        if (!this.slotsTarget.children.length) this.createSlot();
        this.changeTime();
        this.slotsTarget.querySelector("input").focus();
    }

    changeTime() {
        this.timesTarget.value = Array.from(this.slotsTarget.querySelectorAll("input"))
            .map(input => input.value).filter(Boolean).join(", ");
    }
}
