document.addEventListener("DOMContentLoaded", () => {
    if (!easyReviewData.enable_reviews) {
        return;
    }

    let annotations = [...easyReviewData.saved_annotations];

    const annotationList = document.querySelector(".er_annotation_list");
    const annotationListItems = document.querySelector(".er_annotation_list_items");
    const annotationListToggle = document.querySelector(".er_annotation_list_toggle");
    const editingAnnotationIds = new Set();

    let easyReviewOn = false;

    let departmentColors = easyReviewData.department_colors;

    let adminBarDepartments = document.querySelectorAll(".ez-review-department-option");

    let currentReview = "general";

    adminBarDepartments.forEach(department => {
        department.addEventListener("click", (e) => {
            e.preventDefault();
            e.stopPropagation();
            currentReview = department.id.replace("wp-admin-bar-ez_review_", "");
        });
    });

   let ticking = false;

    window.addEventListener("scroll", () => {
        if (!easyReviewOn || ticking) return;

        ticking = true;

        requestAnimationFrame(() => {
            syncAnnotations();
            ticking = false;
        });
    });

    let resizeTimeout;

    // Menus open and carousels rotate without the page scrolling, so re-check
    // regularly while review mode is on.
    let visibilityInterval = null;

    window.addEventListener("resize", () => {
        if (!easyReviewOn) return;

        clearTimeout(resizeTimeout);

        resizeTimeout = setTimeout(() => {
            syncAnnotations();
        }, 100);
    });

    // Whether each annotation's element is currently hidden (closed menu, off-screen slide...).
    const targetHidden = new Map();

    // Departments picked in the list's filter. Empty means show all.
    const departmentFilter = new Set();

    function isDepartmentShown(department) {
        return departmentFilter.size === 0 || departmentFilter.has(department);
    }

    /** Make sure a department isn't filtered out, e.g. after adding an annotation to it. */
    function showDepartment(department) {
        if (!isDepartmentShown(department)) departmentFilter.add(department);
    }

    function syncAnnotations() {
        if (!easyReviewOn) return;

        // Cards whose elements are hidden sit on the nearest visible parent;
        // this tracks how far down to stack the next card on the same parent.
        const stacks = new Map();

        annotations.forEach(data => {
            if (editingAnnotationIds.has(data.id)) return;

            const target = getAnnotationTarget(data);
            if (!target) return;

            let annotation = document.getElementById(data.id);

            if (!annotation) {
                renderAnnotation(data, false);
                return;
            }

            positionAnnotation(annotation, data, stacks);
        });
    }

    function getAnnotationLayer() {
        let layer = document.querySelector(".er_annotation_layer");

        if (!layer) {
            layer = document.createElement("div");
            layer.className = "er_annotation_layer";
            document.body.appendChild(layer);
        }

        return layer;
    }


    startEZReview();

    let ezReviewToggle = document.querySelector(".ez_review_admin_btn [title='Start/Stop Easy Review']");
    // let ezReviewIndicator = document.querySelector(".er_review_indicator");

    ezReviewToggle.addEventListener("click", (e) => {
        e.preventDefault();
        e.stopPropagation();

        easyReviewOn = !easyReviewOn;

        if(easyReviewOn) {
            // ezReviewIndicator.style.display = "block";
            annotationList.style.display = "flex";
            document.body.classList.toggle("easy-review-active", easyReviewOn);

            buildAnnotationList();

            setTimeout(syncAnnotations, 300);
            setTimeout(syncAnnotations, 1000);

            clearInterval(visibilityInterval);
            visibilityInterval = setInterval(syncAnnotations, 750);
        } else {
            clearInterval(visibilityInterval);
            annotationList.style.display = "none";
            // ezReviewIndicator.style.display = "none";
            document.body.classList.toggle("easy-review-active", easyReviewOn);
            annotations.forEach(annotation => {
                document.querySelector(annotation.selector)?.style.setProperty("outline", "none");
            });
            document.querySelectorAll(".er_annotation_number_tag").forEach(tag => tag.remove());
        }
        
        startEZReview();
    }); 
        document.addEventListener("click", (e) => {
            if(!easyReviewOn) {
                return;
            }
            // Prevent a tags from following href when clicked
            const link = e.target.closest("a");

            if (link && !link.closest(".er_annotation_list")) {
                e.preventDefault();
            }
            // Prevent annotation form from being created when clicking these elements
            if (e.target.closest(".er_review_form_close")) return;
            if (e.target.closest(".er_review_form_wrapper")) return;
            if (e.target.closest(".er_annotation")) return;
            if (e.target.closest(".er_review_toggle")) return;
            if (e.target.closest("#wpadminbar")) return;
            if (e.target.closest(".er_annotation_list")) return;
            const formWrapper = createInputForm(e);
            document.body.appendChild(formWrapper);
            // Check if form is overflowing out of viewport and move back to fit if needed
            const formOverflowCheck = checkElementOverflow(formWrapper);
            if (formOverflowCheck.isOutside) {
                if(formOverflowCheck.right > 0) {
                    formWrapper.style.left = (e.pageX - formOverflowCheck.right) + "px";
                }
                if (formOverflowCheck.bottom > 0) {
                    formWrapper.style.top = (e.pageY - formOverflowCheck.bottom) + "px";
                }
            }
        });

        function checkElementOverflow(el) {
            const elementRect = el.getBoundingClientRect();
            const vWidth = document.documentElement.clientWidth;
            const vHeight = document.documentElement.clientHeight;

            return {
                // Amount outside top (px)
                top: elementRect.top < 0 ? Math.abs(elementRect.top) : 0,
                // Amount outside bottom (px)
                bottom: elementRect.bottom > vHeight ? elementRect.bottom - vHeight : 0,
                // Amount outside left (px)
                left: elementRect.left < 0 ? Math.abs(elementRect.left) : 0,
                // Amount outside right (px)
                right: elementRect.right > vWidth ? elementRect.right - vWidth : 0,
                // Boolean check
                isOutside: elementRect.top < 0 || elementRect.left < 0 || elementRect.bottom > vHeight || elementRect.right > vWidth
            };
        }

        function startEZReview() {
            document.querySelectorAll(".er_annotation, .er_review_form_wrapper").forEach(el => {
                el.remove();
            });

            document.querySelectorAll(".er_annotation_number_tag").forEach(tag => {
                tag.remove();
            });

            document.querySelectorAll(
                ".er_annotation, .er_review_form_wrapper, .er_annotation_anchor"
            ).forEach(el => {
                el.remove();
            });

            if (!easyReviewOn) return;

            annotations.forEach(renderAnnotationAnchor);
            annotations.forEach(annotation => renderAnnotation(annotation, false));
        }

        function createInputForm(event) {

            document.querySelectorAll(".er_review_form_wrapper").forEach(el => el.remove());

            const wrapper = document.createElement("div");

            wrapper.className = "er_review_form_wrapper";
            wrapper.style.left = event.pageX + "px";
            wrapper.style.top = event.pageY + "px";

            wrapper.innerHTML = `
                <div class="er_review_form_close"><img src="${easyReviewData.close_svg}" alt="close icon" class="er_annotation_close_form_icon"></div>
                <form class="er_review_form">
                    <textarea rows="3" cols="40" name="review" placeholder="Enter note"></textarea>
                    <select name="department">
                        <option value="copy" ${currentReview === "copy" ? "selected" : ""}>Copy</option>
                        <option value="design" ${currentReview === "design" ? "selected" : ""}>Design</option>
                        <option value="development" ${currentReview === "development" ? "selected" : ""}>Development</option>
                        <option value="general" ${currentReview === "general" ? "selected" : ""}>General</option>
                    </select>
                    ${effortFieldHtml("")}
                    <button type="submit">Add</button>
                </form>
            `;

            const form = wrapper.querySelector(".er_review_form");

            form.addEventListener("submit", async (e) => {

                e.preventDefault();

                const effortMinutes = readEffortField(form);
                if (effortMinutes === null) return;

                const rect = event.target.getBoundingClientRect();

                const annotation = {
                    id: crypto.randomUUID(),
                    text: form.review.value,
                    department: form.department.value,
                    effortMinutes,
                    selector: getElementSelector(event.target),
                    fallbackSelector: getElementSelector(getAnnotationVisualParent(event.target)),
                    location: describeElementLocation(event.target),
                    offsetXPercent: (event.clientX - rect.left) / rect.width,
                    offsetYPercent: (event.clientY - rect.top) / rect.height,
                    pageX: event.pageX,
                    pageY: event.pageY,
                    dateCreated: getFormattedDateTime(),
                    resolution: getScreenSize()
                };

                annotations.push(annotation);

                showDepartment(annotation.department);
                buildAnnotationList();

                renderAnnotationAnchor(annotation);

                renderAnnotation(annotation, true);

                wrapper.remove();

                // Save to backend
                await saveAnnotation(annotation);
                
            });

            const formClose = wrapper.querySelector(".er_review_form_close");

            formClose.addEventListener("click", async (e) => {
                e.stopPropagation();
                wrapper.remove();
            });

            return wrapper;
        }

        function getScreenSize() {
            const screenSize = `${window.innerWidth} x ${window.innerHeight}`;
            return screenSize;
        }

        function renderAnnotationAnchor(data) {
            if (document.getElementById("anchor-" + data.id)) return;

            const marker = document.createElement("div");
            marker.id = "anchor-" + data.id;
            marker.className = "er_annotation_anchor";

            marker.style.position = "absolute";
            marker.style.left = (data.pageX || 0) + "px";
            marker.style.top = (data.pageY || 0) + "px";
            marker.style.width = "1px";
            marker.style.height = "1px";
            marker.style.pointerEvents = "none";
            marker.style.opacity = "0";

            document.body.appendChild(marker);
        }

        function renderAnnotation(data, newAnnotation) {
            const target = getAnnotationTarget(data);

            if (!target) return;

            target.style.outline = `solid 1px ${departmentColors[data.department]}`;

            const annotationListNumber = annotations.findIndex(annotation => annotation.id === data.id) + 1;

            const elementAnnotationNumberTag = document.createElement("div");
            elementAnnotationNumberTag.classList.add("er_annotation_number_tag");
            elementAnnotationNumberTag.dataset.annotationId = data.id;
            elementAnnotationNumberTag.style.backgroundColor = departmentColors[data.department];
            elementAnnotationNumberTag.textContent = annotationListNumber;
            // The tag lives in the top-level annotation layer, not inside the element,
            // so no stacking context or overflow:hidden on the page can cover or clip it.
            // positionAnnotation() places it over the element's top-left corner.
            getAnnotationLayer().appendChild(elementAnnotationNumberTag);

            const annotation = document.createElement("div");
            annotation.className = "er_annotation";
            annotation.id = data.id;
            annotation.style.borderColor = departmentColors[data.department] || "#fff";

            annotation.addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();
            });

            annotation.innerHTML = `
                <div class="er_annotation_options_container">
                    <div class="er_annotation_date_popup">${data.dateCreated}</div>
                    <div class="er_annotation_number" style="background-color: ${departmentColors[data.department]}">${annotationListNumber}</div>
                    <div class="er_annotation_divider"></div>
                    <div class="er_annotation_date"><img src="${easyReviewData.clock_svg}" alt="clock icon" class="er_annotation_clock_icon"></div>
                    <div class="er_annotation_divider"></div>
                    <div class="er_annotation_edit"><img src="${easyReviewData.edit_svg}" alt="edit icon" class="er_annotation_edit_icon"></div>
                    <div class="er_annotation_divider"></div>
                    <div class="er_annotation_minimize"><img src="${easyReviewData.minimize_svg}" alt="minimize icon" class="er_annotation_minimize_icon"></div>
                    <div class="er_annotation_divider"></div>
                    <div class="er_annotation_complete" title="Mark complete"><img src="${easyReviewData.check_svg}" alt="complete icon" class="er_annotation_complete_icon"></div>
                    <div class="er_annotation_divider"></div>
                    <div class="er_annotation_close" title="Delete"><img src="${easyReviewData.trash_svg}" alt="delete icon" class="er_annotation_close_icon"></div>
                </div>
            `;

            annotation.querySelector(".er_annotation_date").addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();

                const datePopup = annotation.querySelector(".er_annotation_date_popup");

                datePopup.classList.toggle("er_annotation_date_popup_active");
            });

            // Shown only while the element is hidden (see .er_annotation_target_hidden).
            const hiddenNote = document.createElement("div");
            hiddenNote.className = "er_annotation_hidden_note";
            const location = getAnnotationLocation(data);
            hiddenNote.textContent = "Not visible right now" + (location ? ": " + location : "");
            annotation.appendChild(hiddenNote);

            const annotationText = document.createElement("p");
            renderTextWithLinks(annotationText, data.text);
            annotation.appendChild(annotationText);

            getAnnotationLayer().appendChild(annotation);

            if (newAnnotation && data.pageX !== undefined && data.pageY !== undefined) {
                annotation.style.left = data.pageX + "px";
                annotation.style.top = data.pageY + "px";
            } else {
                positionAnnotation(annotation, data);
            }

            // addAnnotationToList(data, annotationListNumber);

            annotation.querySelector(".er_annotation_edit_icon").addEventListener("click", async (e) => {
                e.preventDefault();
                e.stopPropagation();

                editingAnnotationIds.add(data.id);

                const annotationRect = annotation.getBoundingClientRect();

                annotation.remove();

                const editFormWrapper = createEditInputForm(data);

                editFormWrapper.style.left = window.scrollX + annotationRect.left + "px";
                editFormWrapper.style.top = window.scrollY + annotationRect.top + "px";

                document.body.appendChild(editFormWrapper);
            });

            annotation.querySelector(".er_annotation_minimize_icon").addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();

                const icon = e.currentTarget;

                icon.classList.toggle("minimized");

                const annotationTools = icon.closest(".er_annotation");

                if (icon.classList.contains("minimized")) {

                    icon.src = easyReviewData.maximize_svg;
                    icon.alt = "maximize icon";

                    annotationTools.classList.add("er_annotation_minimized");
                    annotationTools.querySelector("p").style.display = "none";

                } else {

                    icon.src = easyReviewData.minimize_svg;
                    icon.alt = "minimize icon";

                    annotationTools.classList.remove("er_annotation_minimized");
                    annotationTools.querySelector("p").style.display = "block";
                }
            });

            annotation.querySelector(".er_annotation_complete").addEventListener("click", async (e) => {
                e.preventDefault();
                e.stopPropagation();
                await completeAnnotation(data);
            });

            annotation.querySelector(".er_annotation_close").addEventListener("click", async (e) => {
                e.preventDefault();
                e.stopPropagation();
                await deleteAnnotation(data);
            });
        }

        function positionAnnotation(annotation, data, stacks = new Map()) {
            const target = getAnnotationTarget(data);

            if (!target) return;

            if (!isDepartmentShown(data.department)) {
                annotation.style.display = "none";
                setNumberTagVisible(data, false);

                // Leave the outline if a shown annotation is on the same element.
                const sharedWithShown = annotations.some(other =>
                    other !== data && isDepartmentShown(other.department) && getAnnotationTarget(other) === target
                );
                if (!sharedWithShown) target.style.outline = "none";
                return;
            }

            target.style.outline = `solid 1px ${departmentColors[data.department]}`;

            const visibleBox = getVisibleBox(target);
            const hidden = visibleBox === null;
            setTargetHidden(annotation, data, hidden);

            // Hidden elements have no tag; their card says where they are instead.
            setNumberTagVisible(data, !hidden);

            let left;
            let top;

            if (!hidden) {
                const rect = target.getBoundingClientRect();

                // Number tag just above the element's top-left corner.
                const tag = getNumberTag(data);
                if (tag) {
                    tag.style.left = (window.scrollX + rect.left - 1) + "px";
                    tag.style.top = (window.scrollY + rect.top - tag.offsetHeight) + "px";
                }

                const x = data.offsetXPercent !== undefined
                    ? rect.width * data.offsetXPercent
                    : data.offsetX || 0;

                left = window.scrollX + rect.left + x;
                top = window.scrollY + rect.bottom;

                // Show the card while any part of the element, or the card itself
                // (which sits just below the element), is in the window. Checking the
                // whole element keeps cards on elements taller than the window visible.
                const cardTop = rect.bottom;
                const cardBottom = cardTop + annotation.offsetHeight;
                const elementOnScreen = visibleBox.bottom > 0 && visibleBox.top < window.innerHeight
                    && visibleBox.right > 0 && visibleBox.left < window.innerWidth;
                const cardOnScreen = cardBottom > 0 && cardTop < window.innerHeight;

                annotation.style.display = elementOnScreen || cardOnScreen ? "block" : "none";
            } else {
                // Hidden element: always show the card, on the nearest visible parent,
                // stacked below any other cards already placed there.
                const fallback = getVisibleAncestor(target);
                if (!fallback) return;

                annotation.style.display = "block";

                const stackOffset = stacks.get(fallback.element) || 0;
                stacks.set(fallback.element, stackOffset + annotation.offsetHeight + 6);

                left = window.scrollX + fallback.box.left;
                top = window.scrollY + fallback.box.bottom + stackOffset;
            }

            if (Number.isNaN(left) || Number.isNaN(top)) {
                return;
            }

            annotation.style.left = left + "px";
            annotation.style.top = top + "px";

            const marker = document.getElementById("anchor-" + data.id);

            if (marker) {
                marker.style.left = left + "px";
                marker.style.top = top + "px";
            }
        }
        function buildAnnotationList() {
            renderDepartmentFilter();

            annotationListItems?.querySelectorAll(".er_annotation_list_item, .er_annotation_list_empty").forEach(item => {
                item.remove();
            });

            listAnnotationsIDs = [];

            // Numbers stay the same as on the page, even when some are filtered out.
            annotations.forEach((data, index) => {
                if (isDepartmentShown(data.department)) {
                    addAnnotationToList(data, index + 1);
                }
            });

            if (annotations.length > 0 && listAnnotationsIDs.length === 0) {
                const empty = document.createElement("p");
                empty.className = "er_annotation_list_empty";
                empty.textContent = "No annotations in the selected departments. ";

                const showAll = document.createElement("button");
                showAll.type = "button";
                showAll.textContent = "Show all";
                showAll.addEventListener("click", (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    setDepartmentFilter(null);
                });
                empty.appendChild(showAll);

                annotationListItems?.appendChild(empty);
            }
        }

        /**
         * Change the department filter: null shows all, otherwise toggles that
         * department on or off. Updates the list and the page.
         */
        function setDepartmentFilter(department) {
            if (department === null) {
                departmentFilter.clear();
            } else if (departmentFilter.has(department)) {
                departmentFilter.delete(department);
            } else {
                departmentFilter.add(department);
            }

            buildAnnotationList();
            syncAnnotations();
        }

        /** "All" plus one toggle per department, with counts, above the list. */
        function renderDepartmentFilter() {
            if (!annotationListItems) return;

            let bar = annotationList.querySelector(".er_annotation_filter");

            if (!bar) {
                bar = document.createElement("div");
                bar.className = "er_annotation_filter";
                bar.setAttribute("role", "group");
                bar.setAttribute("aria-label", "Filter by department");
                annotationListItems.before(bar);

                bar.addEventListener("click", (e) => {
                    const chip = e.target.closest(".er_annotation_filter_chip");
                    if (!chip) return;

                    e.preventDefault();
                    e.stopPropagation();
                    setDepartmentFilter(chip.dataset.department || null);
                });
            }

            const counts = {};
            annotations.forEach(item => {
                counts[item.department] = (counts[item.department] || 0) + 1;
            });

            bar.textContent = "";
            bar.appendChild(createFilterChip("", "All", annotations.length, departmentFilter.size === 0));

            Object.keys(departmentColors).forEach(department => {
                const label = department.charAt(0).toUpperCase() + department.slice(1);
                bar.appendChild(createFilterChip(department, label, counts[department] || 0, departmentFilter.has(department)));
            });
        }

        function createFilterChip(department, label, count, active) {
            const color = department ? departmentColors[department] : "#1d2327";

            const chip = document.createElement("button");
            chip.type = "button";
            chip.className = "er_annotation_filter_chip";
            chip.dataset.department = department;
            chip.setAttribute("aria-pressed", active ? "true" : "false");
            // Colors come from the plugin settings; the text color is picked to be readable on it.
            chip.style.setProperty("--er-chip-color", color);
            chip.style.setProperty("--er-chip-text", readableTextColor(color));

            if (department) {
                const dot = document.createElement("span");
                dot.className = "er_annotation_filter_dot";
                chip.appendChild(dot);
            }

            chip.append(label);

            const countBadge = document.createElement("span");
            countBadge.className = "er_annotation_filter_count";
            countBadge.textContent = count;
            chip.appendChild(countBadge);

            return chip;
        }

        /** Black or white, whichever reads better on a #rgb / #rrggbb background. */
        function readableTextColor(hex) {
            let value = String(hex || "").replace("#", "");
            if (value.length === 3) value = value.split("").map(c => c + c).join("");

            const [r, g, b] = [0, 2, 4].map(i => parseInt(value.slice(i, i + 2), 16));
            if ([r, g, b].some(Number.isNaN)) return "#fff";

            return (0.299 * r + 0.587 * g + 0.114 * b) / 255 > 0.6 ? "#1d2327" : "#fff";
        }

        function getNumberTag(data) {
            return document.querySelector(`.er_annotation_number_tag[data-annotation-id="${CSS.escape(data.id)}"]`);
        }

        function setNumberTagVisible(data, visible) {
            const tag = getNumberTag(data);
            if (tag) tag.style.display = visible ? "" : "none";
        }

        let listAnnotationsIDs = [];
        
        function addAnnotationToList(data, listNumber) {
            if(listAnnotationsIDs.find(id => id === data.id)) {
                return;
            }
            const listAnnotation = document.createElement("div");
            listAnnotation.classList.add("er_annotation_list_item");
            listAnnotation.dataset.annotationId = data.id;
            listAnnotation.classList.toggle("er_annotation_list_item_hidden", targetHidden.get(data.id) === true);
            listAnnotation.innerHTML = `
                <a href="#anchor-${data.id}" class="er_annotation_list_item_link">
                    <div class="er_annotation_list_item_number er_annotation_number" style="background-color: ${departmentColors[data.department]}">
                        ${listNumber}
                    </div>
                    <div class="er_annotation_list_item_text">
                        <span class="er_annotation_list_item_hidden_badge">Hidden element</span>
                        <p class="er_annotation_list_item_review"></p>
                        <p class="er_annotation_list_item_location"></p>
                        <p class="er_annotation_list_item_date">${data.dateCreated}</p>
                        <p class="er_annotation_list_item_date">${data.resolution}</p>
                        ${data.effortMinutes ? `<p class="er_annotation_list_item_date">Effort: ${formatEffort(data.effortMinutes)}</p>` : ""}
                    </div>
                    <div class="er_annotation_list_item_actions">
                        <img class="er_annotation_list_item_complete" src="${easyReviewData.check_svg}" alt="complete icon" title="Mark complete">
                        <img class="er_annotation_list_item_close" src="${easyReviewData.trash_svg}" alt="delete icon" title="Delete">
                    </div>
                </a>
            `;

            // Filled in with DOM nodes, not innerHTML, so note text can't inject HTML.
            renderTextWithLinks(listAnnotation.querySelector(".er_annotation_list_item_review"), data.text);
            listAnnotation.querySelector(".er_annotation_list_item_location").textContent = getAnnotationLocation(data);

            listAnnotationsIDs.push(data.id);

            listAnnotation.querySelector(".er_annotation_list_item_complete").addEventListener("click", async (e) => {
                e.preventDefault();
                e.stopPropagation();
                await completeAnnotation(data);
            });

            listAnnotation.querySelector(".er_annotation_list_item_close").addEventListener("click", async (e) => {
                e.preventDefault();
                e.stopPropagation();
                await deleteAnnotation(data);
            });

            annotationListItems?.appendChild(listAnnotation);
        }

        function createEditInputForm(oldAnnotation) {
            const target = getAnnotationTarget(oldAnnotation);

            if (!target) return document.createElement("div");

            const targetRect = target.getBoundingClientRect();

            const wrapper = document.createElement("div");
            wrapper.className = "er_review_form_wrapper";
            wrapper.style.left =
                window.scrollX +
                targetRect.left +
                (targetRect.width * oldAnnotation.offsetXPercent) +
                "px";

            wrapper.style.top =
                window.scrollY +
                targetRect.top +
                (targetRect.height * oldAnnotation.offsetYPercent) +
                "px";

            wrapper.innerHTML = `
                <div class="er_review_form_close"><img src="${easyReviewData.close_svg}" alt="close icon" class="er_annotation_close_form_icon"></div>
                <form class="er_review_form">
                    <textarea rows="3" cols="40" name="review" placeholder="Enter note">${oldAnnotation.text}</textarea>
                    <select name="department">
                        <option value="copy" ${oldAnnotation.department === "copy" ? "selected" : ""}>Copy</option>
                        <option value="design" ${oldAnnotation.department === "design" ? "selected" : ""}>Design</option>
                        <option value="development" ${oldAnnotation.department === "development" ? "selected" : ""}>Development</option>
                        <option value="general" ${oldAnnotation.department === "general" ? "selected" : ""}>General</option>
                    </select>
                    ${effortFieldHtml(oldAnnotation.effortMinutes)}
                    <button type="submit">Save</button>
                </form>
            `;

            const form = wrapper.querySelector(".er_review_form");

            form.addEventListener("submit", async (e) => {
                e.preventDefault();

                const effortMinutes = readEffortField(form);
                if (effortMinutes === null) return;

                const updatedAnnotation = {
                    // Keep the same id so the server updates the existing Wrike task.
                    id: oldAnnotation.id,
                    text: form.review.value,
                    department: form.department.value,
                    effortMinutes,
                    selector: oldAnnotation.selector,
                    fallbackSelector : oldAnnotation.fallbackSelector,
                    location: oldAnnotation.location,
                    offsetXPercent: oldAnnotation.offsetXPercent,
                    offsetYPercent: oldAnnotation.offsetYPercent,
                    pageX: oldAnnotation.pageX,
                    pageY: oldAnnotation.pageY,
                    dateCreated: getFormattedDateTime(),
                    resolution: getScreenSize()
                };

                annotations = annotations.filter(item => item.id !== oldAnnotation.id);
                annotations.push(updatedAnnotation);
                showDepartment(updatedAnnotation.department);

                editingAnnotationIds.delete(oldAnnotation.id);

                wrapper.remove();

                document.getElementById(oldAnnotation.id)?.remove();
                document.getElementById("anchor-" + oldAnnotation.id)?.remove();
                getNumberTag(oldAnnotation)?.remove();

                renderAnnotationAnchor(updatedAnnotation);
                renderAnnotation(updatedAnnotation);

                await updateAnnotation(updatedAnnotation);

                buildAnnotationList();
            });

            wrapper.querySelector(".er_review_form_close").addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();

                editingAnnotationIds.delete(oldAnnotation.id);

                wrapper.remove();
                renderAnnotation(oldAnnotation);
            });

            return wrapper;
        }

        /** Optional effort box for the add and edit forms. */
        function effortFieldHtml(minutes) {
            const value = minutes ? formatEffort(minutes) : "";
            return `
                <label class="er_review_form_effort">
                    Effort
                    <input type="text" name="effort" placeholder="Optional, e.g. 10m, 1h 30m, 1.5" value="${value}">
                </label>
            `;
        }

        /**
         * Read the form's effort box. Returns whole minutes, "" if blank,
         * or null (after showing a message on the box) if it can't be read.
         */
        function readEffortField(form) {
            const input = form.effort;
            const minutes = parseEffort(input.value);

            input.setCustomValidity(
                minutes === null ? "Enter an effort like 10m, 1h 30m, 1:30 or 1.5 (hours)." : ""
            );

            if (minutes === null) {
                input.reportValidity();
                input.addEventListener("input", () => input.setCustomValidity(""), { once: true });
            }

            return minutes;
        }

        /**
         * Effort text to whole minutes, rounded to the nearest minute.
         * Accepts "10m", "10 min", "1h 30m", "1h30m", "1:30", "2 hours",
         * or a plain number of hours ("1.5", ".25").
         * Returns "" for blank, or null if it can't be read.
         */
        function parseEffort(value) {
            const text = String(value ?? "").trim().toLowerCase();
            if (text === "") return "";

            let minutes = null;
            const clock = text.match(/^(\d+):([0-5]?\d)$/);
            const units = /(\d*\.?\d+)\s*(hours|hour|hrs|hr|h|minutes|minute|mins|min|m)/g;

            if (clock) {
                minutes = Number(clock[1]) * 60 + Number(clock[2]);
            } else if (/^\d*\.?\d+$/.test(text)) {
                minutes = parseFloat(text) * 60;
            } else if (text.replace(units, "").trim() === "") {
                minutes = 0;
                for (const [, amount, unit] of text.matchAll(units)) {
                    minutes += parseFloat(amount) * (unit.startsWith("h") ? 60 : 1);
                }
            }

            if (minutes === null) return null;

            minutes = Math.round(minutes);
            return minutes > 0 ? minutes : null;
        }

        /** 90 -> "1h 30m", 10 -> "10m", 120 -> "2h". */
        function formatEffort(minutes) {
            const hours = Math.floor(minutes / 60);
            const mins = minutes % 60;
            return [hours ? `${hours}h` : "", mins ? `${mins}m` : ""].filter(Boolean).join(" ");
        }

        /**
         * Show note text in an element, turning http(s) URLs into links.
         * Builds DOM nodes rather than HTML, so the text can't inject markup.
         */
        function renderTextWithLinks(element, text) {
            element.textContent = "";
            text = text || "";

            const urlPattern = /https?:\/\/[^\s<>"']+/g;
            let lastIndex = 0;

            for (const match of text.matchAll(urlPattern)) {
                let url = match[0];

                // Leave trailing punctuation outside the link ("see https://site.com/page.").
                // Keep a closing ")" if the URL has an opening one, e.g. Wikipedia links.
                url = url.replace(/[.,;:!?'\]]+$/, "");
                if (url.endsWith(")") && !url.includes("(")) {
                    url = url.replace(/\)+$/, "");
                }

                element.append(text.slice(lastIndex, match.index));

                const link = document.createElement("a");
                link.href = url;
                link.textContent = url;
                link.target = "_blank";
                link.rel = "noopener noreferrer";
                link.className = "er_annotation_text_link";
                // Keep the annotation and list click handlers from cancelling the link.
                link.addEventListener("click", (e) => e.stopPropagation());
                element.append(link);

                lastIndex = match.index + url.length;
            }

            element.append(text.slice(lastIndex));
        }

        async function saveAnnotation(annotation) {
            await sendAnnotationRequest("save_annotation", "Annotation not saved", {
                page_url: window.location.href,
                annotation: JSON.stringify(annotation)
            });
        }

        async function updateAnnotation(annotation) {
            await sendAnnotationRequest("update_annotation", "Edit not saved", {
                page_url: window.location.href,
                annotation: JSON.stringify(annotation)
            });
        }

        /** Mark the annotation's Wrike task complete and take the annotation off the page. */
        async function completeAnnotation(data) {
            removeAnnotationFromPage(data);
            await sendAnnotationRequest("complete_annotation", "Annotation not completed", {
                annotation_id: data.id
            });
        }

        /** Delete the annotation and its Wrike task, after asking. */
        async function deleteAnnotation(data) {
            const message = "Delete this annotation? Its Wrike task will be deleted too. "
                + "Use the checkmark instead to mark it complete.";
            if (!window.confirm(message)) return;

            removeAnnotationFromPage(data);
            await sendAnnotationRequest("delete_annotation", "Annotation not deleted", {
                annotation_id: data.id
            });
        }

        function removeAnnotationFromPage(data) {
            const target = getAnnotationTarget(data);

            annotations = annotations.filter(item => item.id !== data.id);

            target?.style.setProperty("outline", "none");
            getNumberTag(data)?.remove();

            document.getElementById(data.id)?.remove();
            document.getElementById("anchor-" + data.id)?.remove();

            buildAnnotationList();
        }

        /**
         * POST to admin-ajax and show a notice if the request fails,
         * or if it worked but the Wrike part didn't.
         * Returns the response data on success, otherwise null.
         */
        async function sendAnnotationRequest(action, failureLabel, params) {
            let json = null;

            try {
                const response = await fetch(easyReviewData.ajax_url, {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/x-www-form-urlencoded"
                    },
                    body: new URLSearchParams({
                        action,
                        nonce: easyReviewData.nonce,
                        storage_key: easyReviewData.storage_key,
                        ...params
                    })
                });

                // WordPress answers "0" (not JSON) when the user isn't logged in.
                json = await response.json().catch(() => null);

                if (!json) {
                    showNotice(`${failureLabel}. You may be logged out. Reload the page and try again.`, "error");
                    return null;
                }
            } catch (error) {
                showNotice(`${failureLabel}. Check your connection and try again.`, "error");
                return null;
            }

            if (!json.success) {
                const reason = typeof json.data === "string" ? json.data : "Unknown error.";
                showNotice(`${failureLabel}: ${reason}`, "error");
                return null;
            }

            if (json.data && json.data.wrike_error) {
                showNotice(`Saved, but Wrike wasn't updated: ${json.data.wrike_error}`, "warning");
            }

            return json.data;
        }

        function showNotice(message, type) {
            let container = document.querySelector(".er_notice_container");

            if (!container) {
                container = document.createElement("div");
                container.className = "er_notice_container";
                container.setAttribute("role", "status");
                document.body.appendChild(container);
            }

            const notice = document.createElement("div");
            notice.className = `er_notice er_notice_${type}`;

            const text = document.createElement("span");
            text.textContent = message;
            notice.appendChild(text);

            const close = document.createElement("button");
            close.type = "button";
            close.className = "er_notice_close";
            close.setAttribute("aria-label", "Dismiss");
            close.textContent = "×";
            close.addEventListener("click", (e) => {
                e.preventDefault();
                e.stopPropagation();
                notice.remove();
            });
            notice.appendChild(close);

            // Stop clicks on the notice from starting a new annotation.
            notice.addEventListener("click", (e) => e.stopPropagation());

            container.appendChild(notice);

            // Errors stay until dismissed; warnings fade after 10 seconds.
            if (type !== "error") {
                setTimeout(() => notice.remove(), 10000);
            }
        }

        function getAnnotationVisualParent(target) {
            if (!target) return null;

            // Elements that shouldn't contain annotation children
            if (
                target.matches(
                    "img, svg, picture, video, canvas, iframe, input, textarea, select, button"
                )
            ) {
                return target.parentElement;
            }

            return target;
        }

        function getAnnotationTarget(data) {
            return document.querySelector(data.selector) ||
                document.querySelector(data.fallbackSelector);
        }

        /** Record whether an annotation's element is hidden, and mark its card and list item. */
        function setTargetHidden(annotation, data, hidden) {
            targetHidden.set(data.id, hidden);
            annotation.classList.toggle("er_annotation_target_hidden", hidden);

            annotationListItems
                ?.querySelector(`.er_annotation_list_item[data-annotation-id="${CSS.escape(data.id)}"]`)
                ?.classList.toggle("er_annotation_list_item_hidden", hidden);
        }

        /**
         * The part of an element that's actually visible, in viewport coordinates,
         * or null if none is: hidden or see-through (it or a parent), zero size,
         * clipped away by a parent's overflow (closed menus, off-screen carousel
         * slides, scrolled out of a scrolling box), or off the side of the page.
         */
        function getVisibleBox(el) {
            if (!el || !el.isConnected) return null;

            if (el.checkVisibility && !el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) {
                return null;
            }

            let { left, top, right, bottom } = el.getBoundingClientRect();
            if (right - left < 1 || bottom - top < 1) return null;

            // Once an element is position:fixed, its parents' overflow no longer clips it.
            let canBeClipped = true;

            for (let node = el; node && node !== document.documentElement; node = node.parentElement) {
                const style = getComputedStyle(node);

                if (style.display === "none" || style.visibility === "hidden" || parseFloat(style.opacity) === 0) {
                    return null;
                }

                // Any parent that doesn't show overflow clips it: overflow:hidden (closed
                // menus, sliders) and scrolling boxes (scrolled out of view). <body> is
                // skipped because its overflow usually applies to the window itself.
                if (node !== el && node !== document.body && canBeClipped) {
                    const clipsX = style.overflowX !== "visible";
                    const clipsY = style.overflowY !== "visible";

                    if (clipsX || clipsY) {
                        const clip = node.getBoundingClientRect();

                        if (clipsX) {
                            left = Math.max(left, clip.left);
                            right = Math.min(right, clip.right);
                        }
                        if (clipsY) {
                            top = Math.max(top, clip.top);
                            bottom = Math.min(bottom, clip.bottom);
                        }
                        if (right - left < 1 || bottom - top < 1) return null;
                    }
                }

                if (style.position === "fixed") canBeClipped = false;
            }

            // Off the left or right edge of the page, e.g. a slide parked to the side.
            left = Math.max(left, -window.scrollX);
            right = Math.min(right, document.documentElement.scrollWidth - window.scrollX);
            if (right - left < 1) return null;

            return { left, top, right, bottom };
        }

        /** The closest parent with a visible part, e.g. the menu item a dropdown hangs from. */
        function getVisibleAncestor(el) {
            for (let node = el.parentElement; node && node !== document.documentElement; node = node.parentElement) {
                const box = getVisibleBox(node);
                if (box) return { element: node, box };
            }
            return null;
        }

        /** The saved location, or (for annotations made before it was saved) one worked out now. */
        function getAnnotationLocation(data) {
            if (data.location) return data.location;

            const target = getAnnotationTarget(data);
            return target ? describeElementLocation(target) : "";
        }

        const SLIDE_SELECTOR = [
            ".swiper-slide", ".slick-slide", ".splide__slide", ".glide__slide", ".carousel-item",
            ".flickity-cell", ".owl-item", ".f-carousel__slide", '[aria-roledescription="slide"]'
        ].join(", ");

        const CLONED_SLIDE_SELECTOR = [
            ".slick-cloned", ".swiper-slide-duplicate", ".splide__slide--clone", ".glide__slide--clone", ".cloned"
        ].join(", ");

        const SUBMENU_SELECTOR = [
            "ul.sub-menu", "ul.children", ".dropdown-menu", ".mega-menu", ".megamenu",
            '[class*="sub-menu"]:not(li)', '[class*="submenu"]:not(li)', '[class*="mega-menu"]:not(li)',
            "nav ul ul", '[role="menu"]'
        ].join(", ");

        /**
         * A short, human description of where an element is, e.g.
         *   Header › "Services" menu › "Web Design" link
         *   Carousel slide 3 of 5 › "Learn More" button
         */
        function describeElementLocation(el) {
            const context = [];
            let region = "";
            let seenSlide = false;

            for (let node = el.parentElement; node && node !== document.body; node = node.parentElement) {
                if (!seenSlide && node.matches(SLIDE_SELECTOR)) {
                    context.unshift(describeSlide(node));
                    seenSlide = true;
                } else if (node.matches(SUBMENU_SELECTOR)) {
                    const label = getSubmenuLabel(node);
                    context.unshift(label ? `"${label}" menu` : "Dropdown menu");
                } else if (node.matches('[role="dialog"], dialog, .modal, .popup')) {
                    context.unshift("Popup");
                } else if (node.matches('[role="tabpanel"]')) {
                    const tab = node.id && document.querySelector(`[aria-controls="${CSS.escape(node.id)}"]`);
                    const label = tab ? cleanLabel(tab.textContent) : "";
                    context.unshift(label ? `"${label}" tab` : "Tab");
                } else if (node.matches("details")) {
                    const label = cleanLabel(node.querySelector(":scope > summary")?.textContent);
                    context.unshift(label ? `"${label}" section` : "Collapsible section");
                }

                // Keep the outermost page region.
                if (node.matches('header, [role="banner"]')) region = "Header";
                else if (node.matches('footer, [role="contentinfo"]')) region = "Footer";
                else if (node.matches('aside, [role="complementary"]')) region = "Sidebar";
                else if (node.matches('nav, [role="navigation"]') && region === "") {
                    region = cleanLabel(node.getAttribute("aria-label")) || "Navigation";
                }
            }

            const parts = [region, ...context, describeElement(el)].filter(Boolean);
            return parts.join(" › ").slice(0, 300);
        }

        function describeElement(el) {
            const tag = el.tagName.toLowerCase();

            if (tag === "img") {
                const alt = cleanLabel(el.getAttribute("alt"));
                return alt ? `Image "${alt}"` : "Image";
            }

            const link = el.closest("a");
            if (link) return quoteLabel(link, "link");

            const button = el.closest('button, [role="button"]');
            if (button) return quoteLabel(button, "button");

            if (/^h[1-6]$/.test(tag)) return quoteLabel(el, "heading");

            const text = elementText(el);
            return text ? `"${text}"` : `<${tag}> element`;
        }

        function quoteLabel(el, kind) {
            const text = elementText(el);
            return text ? `"${text}" ${kind}` : kind[0].toUpperCase() + kind.slice(1);
        }

        function elementText(el) {
            return cleanLabel(
                el.getAttribute("aria-label") || el.innerText || el.textContent ||
                el.getAttribute("title") || el.querySelector("img[alt]")?.getAttribute("alt")
            );
        }

        /** The text of the menu item a submenu opens from. */
        function getSubmenuLabel(submenu) {
            const owner = submenu.parentElement?.closest("li");
            const trigger = owner
                ? owner.querySelector(":scope > a, :scope > button, :scope > span, :scope > div > a")
                : submenu.previousElementSibling;

            return cleanLabel(trigger?.textContent);
        }

        function describeSlide(slide) {
            // "3 / 5" style labels from Swiper, Splide and others.
            const label = slide.getAttribute("aria-label") || "";
            const counted = label.match(/(\d+)\s*(?:\/|of)\s*(\d+)/i);
            if (counted) return `Carousel slide ${counted[1]} of ${counted[2]}`;

            const siblings = [...slide.parentElement.children].filter(child =>
                child.matches(SLIDE_SELECTOR) && !child.matches(CLONED_SLIDE_SELECTOR)
            );
            const index = siblings.indexOf(slide);

            return index >= 0 ? `Carousel slide ${index + 1} of ${siblings.length}` : "Carousel slide";
        }

        function cleanLabel(text, max = 40) {
            text = (text || "").replace(/\s+/g, " ").trim();
            return text.length > max ? text.slice(0, max - 1).trimEnd() + "…" : text;
        }

        function getElementSelector(el) {
            if (el.id) {
                return `#${CSS.escape(el.id)}`;
            }

            const path = [];

            while (el && el.nodeType === Node.ELEMENT_NODE && el !== document.body) {
                let selector = el.nodeName.toLowerCase();

                if (el.className) {
                    const classes = [...el.classList].map(cls => `.${CSS.escape(cls)}`).join("");
                    selector += classes;
                }

                const parent = el.parentNode;
                const siblings = [...parent.children].filter(child => child.nodeName === el.nodeName);

                if (siblings.length > 1) {
                    selector += `:nth-of-type(${siblings.indexOf(el) + 1})`;
                }

                path.unshift(selector);
                el = parent;
            }

            return path.join(" > ");
        }

        // Annotation List
        annotationListToggle.addEventListener("click", (e) => {
            if (annotationListToggle.classList.contains("list-closed")) {
                annotationListToggle.parentElement.style.width = "250px";
                annotationListToggle.classList.remove("list-closed");
            } else {
                annotationListToggle.classList.add("list-closed");
                annotationListToggle.parentElement.style.width = "0";
            }
        });

        annotationList.addEventListener("click", (e) => {
            const link = e.target.closest(".er_annotation_list_item_link");
            if (!link) return;

            e.preventDefault();

            const annotationId = link
            .getAttribute("href")
            .replace("#anchor-", "");
            const data = annotations.find(item => item.id === annotationId);

            if (!data) return;

            const marker = document.getElementById("anchor-" + annotationId);

            if (!marker) return;

            marker.scrollIntoView({
                behavior: "smooth",
                block: "center"
            });

            setTimeout(syncAnnotations, 700);

            setTimeout(() => {
                syncAnnotations();

                const annotation = document.getElementById(data.id);

                if (annotation) {
                    annotation.classList.add("er_annotation_highlight");

                    setTimeout(() => {
                        annotation.classList.remove("er_annotation_highlight");
                    }, 1200);
                }
            }, 500);
        });

        function getFormattedDateTime() {
            const now = new Date();

            const month = now.getMonth() + 1;
            const day = now.getDate();

            let hours = now.getHours();
            const minutes = now.getMinutes().toString().padStart(2, "0");

            const ampm = hours >= 12 ? "pm" : "am";

            hours = hours % 12;
            hours = hours ? hours : 12;

            return `${month}/${day} ${hours}:${minutes}${ampm}`;
        }

        console.log(getFormattedDateTime());
});