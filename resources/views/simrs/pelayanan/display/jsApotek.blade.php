<script>
    $(document).ready(function() {
        let isSpeaking = false;
        let isUserInteracted = false;
        let isFetchingCall = false;

        document.addEventListener("click", function() {
            isUserInteracted = true;
            document.getElementById("audio-status").textContent = "Suara panggilan aktif";
        }, { once: true });

        $("#fullscreen-btn").on("click", function() {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen();
            } else {
                document.exitFullscreen();
            }
        });

        const clockFormat = new Intl.DateTimeFormat("id-ID", {
            timeZone: "Asia/Jakarta", hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23"
        });
        const dateFormat = new Intl.DateTimeFormat("id-ID", {
            timeZone: "Asia/Jakarta", weekday: "long", day: "numeric", month: "long", year: "numeric"
        });
        function updateClock() {
            const now = new Date();
            $("#display-clock").text(clockFormat.format(now) + " WIB");
            $("#display-date").text(dateFormat.format(now));
        }
        updateClock();
        setInterval(updateClock, 1000);

        // Data refresh preserves the current page so every prescription gets displayed.
        async function loadTableData(route, tableSelector) {
            let response = [];
            const batchSize = 5;
            let page = 0;
            let isLoading = false;
            let hasLoaded = false;
            const table = document.querySelector(tableSelector);
            const panel = table.closest(".table-box");
            const tableBody = table.querySelector("tbody");
            const statusLabels = {
                menunggu: "Menunggu validasi",
                diproses: "Sedang disiapkan",
                selesai: "Sudah diserahkan"
            };

            function addCell(row, value, className = "") {
                const cell = document.createElement("td");
                cell.textContent = value;
                cell.className = className;
                row.appendChild(cell);
                return cell;
            }

            function renderPage() {
                const pageCount = Math.max(1, Math.ceil(response.length / batchSize));
                if (page >= pageCount) page = 0;
                tableBody.replaceChildren();
                const batch = response.slice(page * batchSize, (page + 1) * batchSize);

                if (!batch.length) {
                    const row = document.createElement("tr");
                    const cell = addCell(row, hasLoaded ? "Belum ada antrean resep hari ini." : "Data antrean belum tersedia.", "empty-state");
                    cell.colSpan = 7;
                    tableBody.appendChild(row);
                }

                batch.forEach(item => {
                    const row = document.createElement("tr");
                    const status = Object.hasOwn(statusLabels, item.status_proses) ? item.status_proses : "menunggu";
                    row.className = "queue-row row-" + status;
                    const ticket = document.createElement("span");
                    ticket.className = "ticket-chip";
                    ticket.textContent = item.no_resep;
                    addCell(row, "", "queue-number").appendChild(ticket);
                    const patientLabel = document.createElement("span");
                    patientLabel.className = "patient-label";
                    patientLabel.textContent = item.nm_pasien;
                    patientLabel.title = item.nm_pasien;
                    addCell(row, "", "patient-name").appendChild(patientLabel);
                    const timeClasses = ["time-received", "time-validated", "time-estimated", "time-handed"];
                    [item.waktu_penyerahan_resep, item.waktu_validasi_obat, item.estimasi_dilayani, item.waktu_penyerahan_obat].forEach((time, index) => {
                        const value = time || "Belum tercatat";
                        const isHighlightedTime = index === 2 || index === 3;
                        const cell = addCell(row, isHighlightedTime ? "" : value, timeClasses[index] + (time ? " process-time" : " unrecorded"));
                        if (isHighlightedTime) {
                            const badgeType = index === 2 ? "estimate" : "handover";
                            const timeBadge = document.createElement("span");
                            timeBadge.className = badgeType + "-badge" + (time ? "" : " " + badgeType + "-unrecorded");
                            timeBadge.textContent = value;
                            cell.appendChild(timeBadge);
                        }
                    });
                    const badge = document.createElement("span");
                    badge.className = "status-badge status-" + status;
                    badge.textContent = statusLabels[status];
                    addCell(row, "", "service-status").appendChild(badge);
                    tableBody.appendChild(row);
                });

                panel.querySelector(".page-info").textContent = `Halaman ${page + 1} / ${pageCount} - berganti otomatis`;
            }

            async function fetchData() {
                if (isLoading) return;
                isLoading = true;
                const refreshInfo = panel.querySelector(".refresh-info");
                try {
                    const newData = await $.ajax({ url: route, method: "GET", dataType: "json", timeout: 8000 });
                    if (!Array.isArray(newData)) throw new Error("Respons antrean tidak valid");
                    response = newData;
                    hasLoaded = true;
                    const completed = response.filter(item => item.status_proses === "selesai").length;
                    panel.querySelector(".panel-count").textContent = `${response.length - completed} dalam antrean / ${completed} diserahkan`;
                    refreshInfo.textContent = "Diperbarui " + clockFormat.format(new Date()) + " WIB";
                    refreshInfo.classList.remove("refresh-error");
                    renderPage();
                } catch (error) {
                    refreshInfo.textContent = "Koneksi terputus - mencoba kembali. Data belum diperbarui.";
                    refreshInfo.classList.add("refresh-error");
                    if (!hasLoaded) {
                        panel.querySelector(".panel-count").textContent = "Data belum tersedia";
                        renderPage();
                    }
                } finally {
                    isLoading = false;
                }
            }

            await fetchData();
            setInterval(() => {
                page = (page + 1) % Math.max(1, Math.ceil(response.length / batchSize));
                renderPage();
            }, 8000);
            setInterval(fetchData, 10000);
        }

        async function fetchQueueData() {
            if (isSpeaking || isFetchingCall || !isUserInteracted) return;
            isFetchingCall = true;
            try {
                const response = await $.ajax({
                    url: "{{ route('pelayanan.display.panggilapotek') }}",
                    method: "GET", dataType: "json", timeout: 8000,
                    headers: { "X-Requested-With": "XMLHttpRequest" }
                });
                if (response.length > 0) {
                    const data = response[0];
                    const name = String(data.nm_pasien || "").toLowerCase().replace(/\b\w/g, char => char.toUpperCase());
                    $(".queue-box .number").text(name);
                    $(".queue-box .name").text(data.no_resep);
                    callPatient(name, data.panggil);
                }
            } catch (error) {
                console.error("Gagal mengambil panggilan antrean apotek.");
            } finally {
                isFetchingCall = false;
            }
        }

        function callPatient(name, panggil) {
            if (typeof responsiveVoice === "undefined") {
                document.getElementById("audio-status").textContent = "Suara belum tersedia - periksa koneksi";
                return;
            }
            let modifiedName = name;
            if (name.includes(",")) {
                let title = "";
                let realName = "";
                name.split(",").map(part => part.trim()).forEach(part => {
                    if (/^Ny$/i.test(part)) title = "Nyonya";
                    else if (/^Tn$/i.test(part)) title = "Tuan";
                    else if (/^An$/i.test(part)) title = "Anak";
                    else realName = part;
                });
                if (title && realName) modifiedName = `${title} ${realName}`;
            } else {
                modifiedName = name.replace(/^Ny\b/i, "Nyonya").replace(/^An\b/i, "Anak")
                    .replace(/^Nn\b/i, "Nona").replace(/^Tn\b/i, "Tuan");
            }

            isSpeaking = true;
            const speak = () => {
                responsiveVoice.speak(`Pasien atas nama ${modifiedName}, silakan menuju loket pengambilan obat.`, "Indonesian Female", {
                    pitch: 1, rate: 0.9, volume: 1,
                    onerror: () => { isSpeaking = false; },
                    onend: async function() {
                        try {
                            await $.ajax({
                                url: "{{ route('pelayanan.display.updateapotek') }}",
                                method: "PUT", timeout: 8000, data: { panggil: panggil },
                                headers: { "X-Requested-With": "XMLHttpRequest", "X-CSRF-TOKEN": "{{ csrf_token() }}" }
                            });
                        } catch (error) {
                            console.error("Gagal memperbarui panggilan antrean apotek.");
                        } finally {
                            isSpeaking = false;
                        }
                    }
                });
            };
            const bellSound = new Audio("{{ asset('plugins/audio/Airport_Bell.mp3') }}");
            let hasSpoken = false;
            const startSpeaking = () => {
                if (hasSpoken) return;
                hasSpoken = true;
                speak();
            };
            bellSound.onended = startSpeaking;
            bellSound.onerror = startSpeaking;
            bellSound.play().catch(startSpeaking);
        }

        loadTableData("{{ route('pelayanan.display.nonracikan') }}", "#fixed-header-datatable");
        loadTableData("{{ route('pelayanan.display.racikan') }}", "#fixed-header-datatable-2");
        fetchQueueData();
        setInterval(fetchQueueData, 2000);
    });
</script>
