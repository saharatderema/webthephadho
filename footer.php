    <footer>
        <div class="container">
            <div class="footer-grid">
                <div class="contact-info">
                    <h4>สำนักงานสาธารณสุขอำเภอเทพา</h4>
                    <p><i class="fas fa-map-marker-alt"></i> เลขที่ 190 ถ.เกษตรขันต์ อ.เทพา จ.สงขลา 90150</p>
                    <p><i class="fas fa-phone-alt"></i> โทร: (074) 376-296</p>
                    <p><i class="fas fa-phone-alt"></i> ฉุกเฉิน: (074) 376-296</p>
                    <p><i class="fas fa-envelope"></i> admin@thephadho.moph.go.th</p>
                </div>
                <div>
                    <h4>ลิงก์ด่วน</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> บริการของเรา</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> ตารางแพทย์</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> เอกสารดาวน์โหลด</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> คำถามที่พบบ่อย</a>
                </div>
                <div>
                    <h4>สำหรับผู้ป่วย</h4>
                    <a href="#"><i class="fas fa-chevron-right"></i> การนัดหมาย</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> สิทธิผู้ป่วย</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> คำแนะนำก่อนพบแพทย์</a>
                    <a href="#"><i class="fas fa-chevron-right"></i> รีวิวและคำบอกเล่า</a>
                </div>
                <div>
                    <h4>ติดตามเรา</h4>
                    <a href="#"><i class="fab fa-facebook-square"></i> Facebook</a>
                    <a href="#"><i class="fab fa-line"></i> Line Official</a>
                    <a href="#"><i class="fab fa-youtube"></i> YouTube</a>
                    <a href="#"><i class="fab fa-tiktok"></i> TikTok</a>
                </div>
            </div>
            <div class="footer-bottom">
                &copy; 2568 สำนักงานสาธารณสุขอำเภอเทพา | ออกแบบและพัฒนาเพื่อชุมชนสุขภาพดี
            </div>
        </div>
    </footer>

    <!-- ===== JAVASCRIPT ===== -->
    <script>
        // =============================================
        // 1. DROPDOWN MENU
        // =============================================
        (function() {
            const dropdownTriggers = document.querySelectorAll('.dropdown-trigger');
            
            dropdownTriggers.forEach(trigger => {
                const dropdownMenu = trigger.querySelector('.dropdown-menu');
                
                trigger.addEventListener('mouseenter', function(e) {
                    document.querySelectorAll('.dropdown-menu.show').forEach(menu => {
                        if (menu !== dropdownMenu) {
                            menu.classList.remove('show');
                        }
                    });
                    dropdownMenu.classList.add('show');
                });
                
                trigger.addEventListener('mouseleave', function(e) {
                    setTimeout(() => {
                        if (!trigger.matches(':hover') && !dropdownMenu.matches(':hover')) {
                            dropdownMenu.classList.remove('show');
                        }
                    }, 100);
                });
                
                trigger.addEventListener('click', function(e) {
                    e.preventDefault();
                    if (window.innerWidth <= 768) {
                        const isOpen = dropdownMenu.classList.contains('show');
                        
                        document.querySelectorAll('.dropdown-menu.show').forEach(menu => {
                            if (menu !== dropdownMenu) {
                                menu.classList.remove('show');
                            }
                        });
                        
                        dropdownMenu.classList.toggle('show');
                    }
                });
            });
            
            document.addEventListener('click', function(e) {
                if (!e.target.closest('.dropdown-trigger')) {
                    document.querySelectorAll('.dropdown-menu.show').forEach(menu => {
                        menu.classList.remove('show');
                    });
                }
            });
        })();

        // =============================================
        // 2. HERO SLIDESHOW (อัตโนมัติ 3 วินาที + หยุดเมื่อ hover)
        // =============================================
        (function() {
            const slides = document.querySelectorAll('.slide');
            const dots = document.querySelectorAll('.dot');
            const prevBtn = document.getElementById('prevSlide');
            const nextBtn = document.getElementById('nextSlide');
            let currentIndex = 0;
            let slideInterval;
            let isPaused = false;

            function goToSlide(index) {
                slides.forEach(s => s.classList.remove('active'));
                dots.forEach(d => d.classList.remove('active'));

                if (index < 0) index = slides.length - 1;
                if (index >= slides.length) index = 0;

                currentIndex = index;
                slides[currentIndex].classList.add('active');
                dots[currentIndex].classList.add('active');
            }

            function nextSlide() {
                goToSlide(currentIndex + 1);
            }

            function prevSlide() {
                goToSlide(currentIndex - 1);
            }

            function startAutoPlay() {
                if (isPaused) return;
                stopAutoPlay();
                slideInterval = setInterval(nextSlide, 3000);
            }

            function stopAutoPlay() {
                if (slideInterval) {
                    clearInterval(slideInterval);
                    slideInterval = null;
                }
            }

            function pauseAutoPlay() {
                isPaused = true;
                stopAutoPlay();
            }

            function resumeAutoPlay() {
                isPaused = false;
                startAutoPlay();
            }

            nextBtn.addEventListener('click', function() {
                nextSlide();
                resumeAutoPlay();
            });

            prevBtn.addEventListener('click', function() {
                prevSlide();
                resumeAutoPlay();
            });

            dots.forEach(dot => {
                dot.addEventListener('click', function() {
                    const index = parseInt(this.getAttribute('data-index'));
                    goToSlide(index);
                    resumeAutoPlay();
                });
            });

            const slider = document.getElementById('heroSlider');
            
            slider.addEventListener('mouseenter', pauseAutoPlay);
            slider.addEventListener('mouseleave', resumeAutoPlay);

            startAutoPlay();

            document.addEventListener('keydown', function(e) {
                if (e.key === 'ArrowLeft') {
                    prevSlide();
                    resumeAutoPlay();
                } else if (e.key === 'ArrowRight') {
                    nextSlide();
                    resumeAutoPlay();
                }
            });

            let touchStartX = 0;
            let touchEndX = 0;

            slider.addEventListener('touchstart', function(e) {
                touchStartX = e.changedTouches[0].screenX;
            });

            slider.addEventListener('touchend', function(e) {
                touchEndX = e.changedTouches[0].screenX;
                const diff = touchStartX - touchEndX;
                if (Math.abs(diff) > 50) {
                    if (diff > 0) {
                        nextSlide();
                    } else {
                        prevSlide();
                    }
                    resumeAutoPlay();
                }
            });
        })();

        // =============================================
        // 3. TOGGLE MOBILE MENU
        // =============================================
        const menuToggle = document.getElementById('menuToggle');
        const navMenu = document.getElementById('navMenu');

        menuToggle.addEventListener('click', function() {
            navMenu.classList.toggle('open');
            const icon = this.querySelector('i');
            if (navMenu.classList.contains('open')) {
                icon.classList.remove('fa-bars');
                icon.classList.add('fa-times');
            } else {
                icon.classList.remove('fa-times');
                icon.classList.add('fa-bars');
            }
        });

        document.querySelectorAll('#navMenu a').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth <= 768) {
                    if (!link.classList.contains('dropdown-toggle')) {
                        navMenu.classList.remove('open');
                        const icon = menuToggle.querySelector('i');
                        icon.classList.remove('fa-times');
                        icon.classList.add('fa-bars');
                    }
                }
            });
        });

        // =============================================
        // 4. SMOOTH SCROLL FOR ANCHOR LINKS
        // =============================================
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function(e) {
                const targetId = this.getAttribute('href');
                if (targetId === '#') {
                    e.preventDefault();
                    return;
                }
                const targetElement = document.querySelector(targetId);
                if (targetElement) {
                    e.preventDefault();
                    targetElement.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                }
            });
        });

        console.log('✅ สำนักงานสาธารณสุขอำเภอเทพา - หน้าหลัก พร้อมใช้งาน');
        console.log('📸 รูปภาพที่ใช้: slide1.png - slide5.png (โฟลเดอร์ img/)');
        console.log('📌 ขนาด Slideshow: 1920x600 พิกเซล');
        console.log('⏱️ เปลี่ยนสไลด์อัตโนมัติทุก 3 วินาที');
    </script>
</body>
</html>
