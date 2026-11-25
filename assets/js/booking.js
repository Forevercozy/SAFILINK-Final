confirmButton?.addEventListener("click", () => {
        if (previewCompleted) return;

        for (let step = 1; step <= 3; step++) {
            if (!validateStep(step)) {
                showStep(step);
                return;
            }
        }

        if (!validateStep(4)) return;

        previewCompleted = true;

        const bookingPrice = calculatePrice();

        const localBooking = {
            customerEmail: document.getElementById(
                "customerEmail"
            )?.value.trim() || "",

            customerPhone: document.getElementById(
                "customerPhone"
            )?.value.trim() || "",

            instructions: document.getElementById(
                "bookingInstructions"
            )?.value.trim() || "",

            id: `FUA-${Date.now()}`,
            cleanerId: selectedCleaner
                ? selectedCleaner.id
                : null,
            cleanerName: selectedCleaner
                ? selectedCleaner.name
                : "Not selected",
            serviceId: selectedService,
            service: selectedService
                ? services[selectedService].name
                : "Not selected",
            date: bookingDate?.value || "",
            time: selectedTime,
            size: document.getElementById(
                "propertySize"
            )?.value || "small",
            frequency: document.getElementById(
                "cleaningFrequency"
            )?.value || "once",
            customerName: document.getElementById(
                "customerName"
            )?.value.trim() || "",
            county: document.getElementById(
                "bookingCounty"
            )?.value || "",
            address: document.getElementById(
                "bookingAddress"
            )?.value.trim() || "",
            total: bookingPrice.total,

            specifications: {
                laundryItems: document.getElementById("laundryItems")?.value,
                laundryBedding: document.getElementById("laundryBedding")?.value,
                laundryIroning: document.getElementById("laundryIroning")?.value,
                vehicleType: document.getElementById("vehicleType")?.value,
                vehiclePackage: document.getElementById("vehiclePackage")?.value,
                officeArea: document.getElementById("officeArea")?.value,
                officeEquipment: document.getElementById("officeEquipment")?.value,
                gardenTask: document.getElementById("gardenTask")?.value,
                gardenArea: document.getElementById("gardenArea")?.value,
                intensiveCleaning:
                    document.getElementById("intensiveCleaning")?.checked || false
            },

            deepCleaning: selectedService === "deep"
                ? getDeepCleaningSelections()
                : null,

            status: "preview",
            createdAt: new Date().toISOString()
        };

        try {
            const existing = JSON.parse(
                localStorage.getItem("fuaBookingPreviews")
                || "[]"
            );

            const previews = Array.isArray(existing)
                ? existing
                : [];

            previews.unshift(localBooking);

            localStorage.setItem(
                "fuaBookingPreviews",
                JSON.stringify(previews)
            );
        } catch (error) {
            console.warn(
                "Could not save booking preview:",
                error
            );
        }

        const sharedResult =
            window.FUA_BOOKING_STORE?.createBooking({
                ...localBooking,
                status: "pending"
            });

        if (!sharedResult?.success) {
            console.warn(
                "Shared booking was not created:",
                sharedResult?.message
            );
        } else {
            console.log(
                "Shared demonstration booking created:",
                sharedResult.booking
            );
        }

        if (bookingForm) bookingForm.hidden = true;
        if (bookingSuccess) bookingSuccess.hidden = false;

        renderDetailsInto(
            document.getElementById(
                "bookingSuccessDetails"
            )
        );

        window.scrollTo({
            top: 0,
            behavior: "smooth"
        });
    });