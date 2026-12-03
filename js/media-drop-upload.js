/**
 * @file
 * Media Drop upload interface with Dropzone.
 */

(function ($, Drupal, drupalSettings, once) {
  "use strict";

  // Store upload file data globally per instance
  const uploadFileData = {};

  Drupal.behaviors.mediaDropUpload = {
    attach: function (context, settings) {
      const config = drupalSettings.media_drop || {};
      // Drupal 10 correct use of once()
      const container = once(
        "media-drop-init",
        "#media-drop-upload-container",
        context
      );

      if (container.length === 0) {
        return;
      }

      const $container = $(container[0]);

      // Use user name from config, or localStorage for anonymous users
      let userName =
        config.user_name || localStorage.getItem("media_drop_user_name") || "";

      // Initialize the interface
      this.initInterface($container, config, userName);

      // Initialize Dropzone if the user has permission
      if (config.can_upload) {
        this.initDropzone($container, config);
      }

      // Load existing media if the user has permission
      if (config.can_view) {
        this.loadUserMedia(config);
      }
      // Load existing folders if the user has permission
      if (config.can_create_folder) {
        this.loadUserFolders(config, userName);
      }
    },

    initInterface: function ($container, config, userName) {
      const self = this;

      // Pre-fill user name if available
      if (config.user_name) {
        $("#user-name-input", $container).val(config.user_name);
      }

      // Gérer localStorage pour anonymes
      if (config.is_anonymous) {
        const savedName = localStorage.getItem("media_drop_user_name") || "";
        if (savedName) {
          $("#user-name-input").val(savedName);
        }
      }

      // Folder creation management
      if (config.can_create_folder) {
        $("#create-folder", $container).on("click", function (e) {
          e.preventDefault();
          $("#new-folder-form", $container).show();
        });

        $("#cancel-folder", $container).on("click", function (e) {
          e.preventDefault();
          $("#new-folder-form", $container).hide();
          $("#new-folder-name", $container).val("");
        });

        $("#confirm-folder", $container).on("click", function (e) {
          e.preventDefault();
          self.createFolder(config, $container);
        });
      }
    },

    initDropzone: function ($container, config) {
      const self = this;

      Dropzone.autoDiscover = false;

      const dropzone = new Dropzone("#media-dropzone", {
        thumbnailWidth: 180,
        thumbnailHeight: 180,
        maxThumbnailFilesize: config.max_file_size || 50, // MB
        parallelUploads: 1,
        chunking: true,
        forceChunking: true,
        chunkSize: 2 * 1024 * 1024, // 2 MB
        retryChunks: true,
        retryChunksLimit: 3,
        createImageThumbnails: true,
        url: config.upload_url,
        paramName: "file",
        maxFilesize: config.max_file_size || 125, // MB
        acceptedFiles: config.accepted_files || "image/*,video/*",
        addRemoveLinks: false,
        dictDefaultMessage: Drupal.t("Drag and drop your files here"),
        dictFallbackMessage: Drupal.t(
          "Your browser does not support drag'n'drop"
        ),
        dictFileTooBig: Drupal.t("File is too big (max: {{maxFilesize}}MB)"),
        dictInvalidFileType: Drupal.t("Invalid file type"),
        dictRemoveFile: Drupal.t("Remove from list"),
        dictCancelUpload: Drupal.t("Cancel"),

        // Custom accept function to check for duplicates before upload
        // This runs BEFORE the file is uploaded
        // and can prevent the upload by calling done(errorMessage)
        accept: function (file, done) {
          const userName = $("#user-name-input", $container).val().trim();
          const folder = $("#folder-select", $container).val();

          if (!userName) {
            done(Drupal.t("Please enter your name before dropping files."));
            return;
          }

          if (file.type.startsWith("image/")) {
            // Image
            if (file.size > (config.max_photo_size || 50) * 1024 * 1024) {
              done(
                Drupal.t("Image file is too big (max: {{maxFilesize}}MB)", {
                  "{{maxFilesize}}": config.max_photo_size || 50,
                })
              );
              return;
            }
          } else if (file.type.startsWith("video/")) {
            // Vidéo
            if (file.size > (config.max_video_size || 125) * 1024 * 1024) {
              done(
                Drupal.t("Video file is too big (max: {{maxFilesize}}MB)", {
                  "{{maxFilesize}}": config.max_video_size || 125,
                })
              );
              return;
            }
          }

          const preserveHierarchy = self.shouldPreserveHierarchy($container);

          $.ajax({
            url: config.check_duplicate_url,
            type: "POST",
            dataType: "json",
            data: {
              filename: file.name,
              file_size: file.size,
              user_name: userName,
              subfolder: folder,
              preserve_hierarchy: preserveHierarchy ? 1 : 0,
              relative_path: preserveHierarchy
                ? self.getRelativePath(file)
                : "",
            },
            headers: {
              "X-Requested-With": "XMLHttpRequest",
            },
          })
            .done((response) => {
              if (response.exists) {
                file.isDuplicate = true;
                self.setFileStatus(
                  file,
                  "error",
                  response.message || Drupal.t("This file already exists"),
                  true,
                  dropzone
                );
                // Pass error to done() to prevent Dropzone from uploading
                done(""); // Mark as duplicate, but don't show default error
              } else {
                done(); // ✅ upload autorisé
              }
            })
            .fail(() => {
              // Fallback sécurisé : laisser passer
              done();
            });
        },

        sending: function (file, xhr, formData) {
          const userName = $("#user-name-input", $container).val().trim();
          const folder = $("#folder-select", $container).val();

          console.log("🚀 Sending event triggered for:", file.name);
          console.log("📝 Username:", userName);
          console.log("📁 Folder:", folder);
          console.log("📊 File size:", file.size);
          console.log("📋 Upload URL:", config.upload_url);

          // Check if file is still being checked for duplicates
          if (file.isChecking) {
            console.log("⏳ Still checking for duplicates:", file.name);
            return false;
          }

          // Check if file was marked as duplicate - don't send it
          if (file.isDuplicate) {
            console.log(
              "⏭️ Skipping upload for:",
              file.name,
              "- marked as duplicate"
            );
            return false;
          }

          if (!userName) {
            alert(Drupal.t("Please enter your name before dropping files."));
            this.removeFile(file);
            return false;
          }

          const preserveHierarchy = self.shouldPreserveHierarchy($container);
          const relativePath = preserveHierarchy
            ? self.getRelativePath(file)
            : "";

          formData.append("user_name", userName);
          formData.append("subfolder", folder);
          formData.append("preserve_hierarchy", preserveHierarchy ? "1" : "0");
          formData.append("relative_path", relativePath);

          console.log("✅ FormData prepared, starting upload...");

          // Show uploading status
          self.setFileStatus(file, "uploading", "", false, this);

          // ✅ UPDATED: Merge with existing stored data instead of overwriting
          // Original metadata was already stored in addedfile event
          if (!uploadFileData[file.name]) {
            uploadFileData[file.name] = {};
          }
          uploadFileData[file.name].file = file;
          uploadFileData[file.name].userName = userName;
          uploadFileData[file.name].subfolder = folder;
          uploadFileData[file.name].relativePath = relativePath;
          uploadFileData[file.name].dropzone = this;
          // Keep originalName and mimeType if already stored from addedfile
          if (!uploadFileData[file.name].originalName) {
            uploadFileData[file.name].originalName = file.name;
          }
          if (!uploadFileData[file.name].mimeType) {
            uploadFileData[file.name].mimeType = file.type;
          }
        },

        success: function (file, response) {
          console.log("✅ Success event:", file.name, response);
          if (response.results && response.results[0]) {
            const result = response.results[0];
            if (result.success) {
              self.setFileStatus(file, "success", "", false, this);
              if (typeof Drupal.announce === "function") {
                Drupal.announce(Drupal.t("File uploaded successfully"));
              }
            } else {
              // Handle different error types
              let error_msg = result.error;
              let is_duplicate = false;
              if (result.is_duplicate) {
                error_msg = Drupal.t(
                  "This file already exists (same name and size)"
                );
                is_duplicate = true;
              }
              self.setFileStatus(file, "error", error_msg, is_duplicate, this);
              if (typeof Drupal.announce === "function") {
                Drupal.announce(
                  Drupal.t("Error during upload") + ": " + error_msg,
                  "assertive"
                );
              }
            }
          }
        },

        error: function (file, errorMessage, xhr) {
          console.error("❌ Error event:", file.name);
          console.error("💬 Error message:", errorMessage);
          console.error("🔗 XHR status:", xhr ? xhr.status : "no xhr");
          console.error("📡 XHR response:", xhr ? xhr.response : "no response");

          let displayError = errorMessage;

          // Check if this is a user-initiated cancel (no xhr status and "canceled" in message)
          if (!xhr || !xhr.status) {
            if (
              errorMessage &&
              (errorMessage.includes("canceled") ||
                errorMessage.includes("Canceled"))
            ) {
              displayError = Drupal.t("Upload cancelled by user");
              console.log("✋ User cancelled the upload");
            }
          }

          // If we got an HTML response (error pages), extract a meaningful message
          if (xhr && xhr.status) {
            if (xhr.status === 503) {
              displayError = Drupal.t(
                "Server temporarily unavailable (timeout). Please try again later."
              );
            } else if (xhr.status === 500) {
              displayError = Drupal.t(
                "Server error (500). Please contact support."
              );
            } else if (xhr.status === 403) {
              displayError = Drupal.t("Permission denied.");
            } else if (xhr.status === 404) {
              displayError = Drupal.t("Upload endpoint not found.");
            } else if (xhr.status >= 500) {
              displayError = Drupal.t(
                "Server error (@status). Please try again.",
                { "@status": xhr.status }
              );
            }
          }

          // If errorMessage looks like HTML, use the status-based error instead
          if (
            errorMessage &&
            (errorMessage.includes("<html") ||
              errorMessage.includes("<!DOCTYPE"))
          ) {
            // It's an HTML response, use our custom message
          } else if (errorMessage && !displayError.includes("cancelled")) {
            displayError = errorMessage;
          }

          self.setFileStatus(file, "error", displayError, false, this);
          console.error("Upload error:", errorMessage, xhr);
          if (typeof Drupal.announce === "function") {
            Drupal.announce(
              Drupal.t("Error during upload: @error", {
                "@error": displayError,
              }),
              "assertive"
            );
          }
        },

        // Add custom preview template with status indicator
        previewTemplate:
          `
          <div class="dz-preview">
            <div class="dz-image"><img data-dz-thumbnail /></div>
            <div class="dz-details">
              <div class="dz-filename"><span data-dz-name></span></div>
              <div class="dz-size" data-dz-size></div>
              <div class="dz-status-indicator">
                <span class="dz-status-icon"></span>
                <span class="dz-status-text"></span>
              </div>
              <div class="dz-error-message"><span data-dz-errormessage></span></div>
            </div>
            <div class="dz-progress"><span class="dz-upload" data-dz-uploadprogress></span></div>
            <div class="dz-success-mark"><svg width="24" height="24" viewBox="0 0 54 54" class="icon icon-success"><circle cx="27" cy="27" r="27" fill="#4CAF50"/><path d="M22 35l-8-8m0 0l-4-4m12 0l12-12" stroke="#fff" stroke-width="3" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
            <div class="dz-error-mark"><svg width="24" height="24" viewBox="0 0 54 54" class="icon icon-error"><circle cx="27" cy="27" r="27" fill="#F44336"/><path d="M16 16l22 22m0-22l-22 22" stroke="#fff" stroke-width="3" stroke-linecap="round"/></svg></div>
            <div class="dz-warning-mark"><svg width="24" height="24" viewBox="0 0 54 54" class="icon icon-warning"><circle cx="27" cy="27" r="27" fill="#FF9800"/><text x="27" y="38" font-size="32" font-weight="bold" fill="#fff" text-anchor="middle">!</text></svg></div>
            <div class="dz-action-buttons">
              <button type="button" class="dz-abort-button button button--small button--danger dz-hidden">
                <span class="abort-icon">⊘</span> ` +
          Drupal.t("Abort upload") +
          `
              </button>
              <button type="button" class="dz-retry-button button button--small dz-hidden">
                <span class="retry-icon">↻</span> ` +
          Drupal.t("Retry") +
          `
              </button>
              <a href="javascript:undefined;" class="dz-remove button button--small button--danger" data-dz-remove>` +
          Drupal.t("Remove from list") +
          `</a>
            </div>
          </div>
        `,

        // This event is triggered when all files have been processed (success or error).
        queuecomplete: function () {
          self.showClearSuccessButton($container, this);
          // Reload the media list after ALL files are uploaded.
          self.loadUserMedia(config);
          // Trigger the notification via AJAX.
          self.triggerNotification($container, config);
        },
      });

      // Store dropzone reference for easy access
      $container.data("dropzone", dropzone);

      // Recursive folder drag & drop.
      this.initFolderDrop($container, dropzone);

      console.log("✅ Dropzone initialized successfully");
      console.log("📁 Dropzone config:", {
        url: dropzone.options.url,
        maxFilesize: dropzone.options.maxFilesize,
        acceptedFiles: dropzone.options.acceptedFiles,
        parallelUploads: dropzone.options.parallelUploads,
      });

      // Add event listeners for debugging
      dropzone.on("addedfile", function (file) {
        console.log(
          "📄 File added:",
          file.name,
          "(" + (file.size / 1024 / 1024).toFixed(2) + " MB)"
        );

        // ✅ IMPORTANT: Store original file metadata immediately when added
        // This protects against Dropzone chunking corruption where filename
        // becomes "blob" and MIME type becomes "application/octet-stream".
        // File properties are also kept so identical filenames coming from
        // different folders stay fully independent.
        if (!file._mediaDropOriginalName) {
          file._mediaDropOriginalName = file.name;
        }
        if (!file._mediaDropMimeType) {
          file._mediaDropMimeType = file.type;
        }
        if (!file._mediaDropRelativePath) {
          file._mediaDropRelativePath = file.webkitRelativePath || "";
        }

        if (!uploadFileData[file.name]) {
          uploadFileData[file.name] = {
            file: file,
            originalName: file.name,
            mimeType: file.type,
            relativePath: self.getRelativePath(file),
          };
          console.log("💾 Stored original metadata:", {
            name: file.name,
            type: file.type,
            relativePath: uploadFileData[file.name].relativePath,
          });
        }

        self.setFileStatus(
          file,
          "uploading",
          Drupal.t("Checking for duplicates..."),
          false,
          dropzone
        );
      });

      dropzone.on("thumbnail", function (file, dataUrl) {
        console.log("🖼️ Thumbnail generated:", file.name);
      });

      dropzone.on("uploadprogress", function (file, progress, bytesSent) {
        // console.log('📊 Upload progress for ' + file.name + ':', Math.round(progress) + '%');
      });

      dropzone.on("sending", function (file, xhr, formData) {
        console.log("🚀 Actually sending file:", file.name);
      });
    },

    /**
     * Returns the relative folder path of a file, if any.
     */
    getRelativePath: function (file) {
      let path =
        file._mediaDropRelativePath ||
        file.webkitRelativePath ||
        (uploadFileData[file.name] && uploadFileData[file.name].relativePath) ||
        "";

      return String(path).replace(/\\/g, "/").replace(/^\/+/, "");
    },

    /**
     * Returns whether the folder hierarchy must be preserved.
     */
    shouldPreserveHierarchy: function ($container) {
      return $("#preserve-hierarchy", $container).is(":checked");
    },

    /**
     * Allow dropping folders onto the Dropzone area.
     *
     * Plain file drops are left untouched so the existing behaviour is kept.
     */
    initFolderDrop: function ($container, dropzone) {
      const self = this;
      const element = dropzone.element;

      if (!element) {
        return;
      }

      element.addEventListener(
        "drop",
        function (event) {
          const dataTransfer = event.dataTransfer;
          if (
            !dataTransfer ||
            !dataTransfer.items ||
            !dataTransfer.items.length
          ) {
            return;
          }

          const entries = [];
          for (let i = 0; i < dataTransfer.items.length; i++) {
            const item = dataTransfer.items[i];
            if (item.kind !== "file") {
              return;
            }
            const entry = item.webkitGetAsEntry
              ? item.webkitGetAsEntry()
              : null;
            if (!entry) {
              return;
            }
            entries.push(entry);
          }

          // If no directory is present, let Dropzone handle the drop.
          if (
            !entries.some(function (entry) {
              return entry.isDirectory;
            })
          ) {
            return;
          }

          // A folder is being dropped: stop Dropzone's default handler and
          // add the files ourselves so their relative paths are available.
          event.preventDefault();
          event.stopImmediatePropagation();
          $(element).removeClass("dz-drag-hover");

          self.collectFolderEntries(entries).then(function (files) {
            files.forEach(function (file) {
              dropzone.addFile(file);
            });

            if (typeof Drupal.announce === "function") {
              Drupal.announce(
                Drupal.t("@count file(s) added from the folder.", {
                  "@count": files.length,
                })
              );
            }
          });
        },
        true
      );
    },

    /**
     * Recursively collects files from dropped directory entries.
     */
    collectFolderEntries: function (entries) {
      const files = [];

      const readAllEntries = function (reader) {
        return new Promise(function (resolve) {
          const all = [];
          const readNext = function () {
            reader.readEntries(
              function (batch) {
                if (!batch.length) {
                  resolve(all);
                  return;
                }
                all.push.apply(all, batch);
                readNext();
              },
              function () {
                resolve(all);
              }
            );
          };
          readNext();
        });
      };

      const traverse = function (entry, path) {
        if (entry.isFile) {
          return new Promise(function (resolve) {
            entry.file(
              function (file) {
                file._mediaDropRelativePath = path + file.name;
                files.push(file);
                resolve();
              },
              function () {
                resolve();
              }
            );
          });
        }

        if (entry.isDirectory) {
          return readAllEntries(entry.createReader()).then(function (children) {
            return children.reduce(function (promise, child) {
              return promise.then(function () {
                return traverse(child, path + entry.name + "/");
              });
            }, Promise.resolve());
          });
        }

        return Promise.resolve();
      };

      return entries
        .reduce(function (promise, entry) {
          return promise.then(function () {
            return traverse(entry, "");
          });
        }, Promise.resolve())
        .then(function () {
          return files;
        });
    },

    /**
     * Set the upload status for a file.
     */
    setFileStatus: function (file, status, message, isDuplicate, dropzone) {
      const self = this;
      const $preview = $(file.previewElement);

      // Remove old status classes
      $preview.removeClass("dz-uploading dz-success dz-error dz-duplicate");

      // Helper to show SVG mark and force it to stay visible
      const forceShowMark = function ($mark) {
        const styleStr =
          "display: block !important; position: absolute !important; top: 2px !important; right: 2px !important; width: 24px !important; height: 24px !important; z-index: 20 !important;";
        $mark.attr("style", styleStr);
        $mark[0].style.cssText = styleStr;

        // Keep reapplying the style if Dropzone removes it
        let counter = 0;
        const interval = setInterval(() => {
          if (counter > 20 || !$mark.closest("body").length) {
            clearInterval(interval);
            return;
          }
          const currentDisplay = $mark.css("display");
          if (currentDisplay !== "block") {
            $mark.attr("style", styleStr);
            $mark[0].style.cssText = styleStr;
          }
          counter++;
        }, 50);
      };

      // Helper to hide mark
      const hideMark = function ($mark) {
        $mark.attr("style", "display: none !important;");
        $mark[0].style.cssText = "display: none !important;";
      };

      if (status === "success") {
        file.uploadStatus = "success";
        $preview.addClass("dz-success");
        $preview.find(".dz-status-icon").html("✓");
        $preview.find(".dz-status-text").text(Drupal.t("Transferred"));
        forceShowMark($preview.find(".dz-success-mark"));
        hideMark($preview.find(".dz-error-mark"));
        hideMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-retry-button").addClass("dz-hidden");
        $preview.find(".dz-abort-button").addClass("dz-hidden");
        $preview.find(".dz-remove").removeClass("dz-hidden");
        $preview.find(".dz-error-message").hide();
      } else if (status === "error" && isDuplicate) {
        file.uploadStatus = "error";
        // Duplicate file: show warning, no retry
        $preview.addClass("dz-duplicate");
        $preview.find(".dz-status-icon").html("⚠");
        $preview
          .find(".dz-status-text")
          .text(message || Drupal.t("File exists"));
        $preview.find(".dz-error-message span").text(message || "");
        hideMark($preview.find(".dz-success-mark"));
        hideMark($preview.find(".dz-error-mark"));
        forceShowMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-error-message").show();
        $preview.find(".dz-retry-button").addClass("dz-hidden");
        $preview.find(".dz-abort-button").addClass("dz-hidden");
        $preview.find(".dz-remove").removeClass("dz-hidden");
      } else if (status === "error") {
        file.uploadStatus = "error";
        // Other error: show error, allow retry
        $preview.addClass("dz-error");
        $preview.find(".dz-status-icon").html("✕");
        $preview.find(".dz-status-text").text(message || Drupal.t("Error"));
        $preview.find(".dz-error-message span").text(message || "");
        hideMark($preview.find(".dz-success-mark"));
        forceShowMark($preview.find(".dz-error-mark"));
        hideMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-error-message").show();
        $preview.find(".dz-abort-button").addClass("dz-hidden");
        $preview.find(".dz-remove").removeClass("dz-hidden");

        // Show retry button on error
        const $retryBtn = $preview
          .find(".dz-retry-button")
          .removeClass("dz-hidden");

        // Attach retry handler
        $retryBtn.off("click").on("click", function (e) {
          e.preventDefault();
          e.stopPropagation();
          if (dropzone) {
            self.retryUpload(file, dropzone);
          } else {
            console.error("Dropzone instance not found");
          }
        });
      } else if (status === "uploading") {
        file.uploadStatus = "uploading";
        $preview.addClass("dz-uploading");
        $preview.find(".dz-status-text").text(Drupal.t("Uploading..."));
        hideMark($preview.find(".dz-success-mark"));
        hideMark($preview.find(".dz-error-mark"));
        hideMark($preview.find(".dz-warning-mark"));
        $preview.find(".dz-retry-button").addClass("dz-hidden");
        $preview.find(".dz-abort-button").removeClass("dz-hidden");
        $preview.find(".dz-remove").addClass("dz-hidden");
        $preview.find(".dz-error-message").hide();
        // Force progress bar to show - remove inline style that might override CSS
        const $progress = $preview.find(".dz-progress");
        $progress.removeAttr("style");
        $progress.css("display", "block");

        // Show abort button
        const $abortBtn = $preview.find(".dz-abort-button");
        $abortBtn.off("click").on("click", function (e) {
          e.preventDefault();
          e.stopPropagation();
          console.log("🛑 Abort clicked for:", file.name);
          if (dropzone) {
            console.log("🔴 Cancelling upload and removing file...");
            // Remove the file - this actually stops the XHR request in Dropzone
            dropzone.removeFile(file);
            if (typeof Drupal.announce === "function") {
              Drupal.announce(Drupal.t("Upload cancelled"), "polite");
            }
            console.log("✅ Upload cancelled and file removed");
          }
        });
      }
    },

    /**
     * Retry file upload after error.
     */
    retryUpload: function (file, dropzone) {
      const self = this;

      // ✅ CRITICAL: Restore original filename and MIME type before retry
      // This handles Dropzone chunking issue where filename becomes "blob"
      // and MIME type becomes "application/octet-stream" on retry
      for (const storedName in uploadFileData) {
        const stored = uploadFileData[storedName];
        if (stored.file === file) {
          // Found the stored data for this file - restore original metadata
          console.log("🔄 Restoring original metadata for retry:");
          console.log("  Original name:", stored.originalName);
          console.log("  Original MIME:", stored.mimeType);
          console.log("  Current name:", file.name);
          console.log("  Current MIME:", file.type);

          file.name = stored.originalName;
          file.type = stored.mimeType;

          console.log("✅ Metadata restored - name:", file.name, "type:", file.type);
          break;
        }
      }

      // Fallback for files whose uploadFileData entry was overwritten by
      // another file with the same name (common with recursive folders).
      if (file._mediaDropOriginalName) {
        file.name = file._mediaDropOriginalName;
      }
      if (file._mediaDropMimeType) {
        file.type = file._mediaDropMimeType;
      }

      // Reset file upload state
      file.upload = {
        progress: 0,
        total: file.size,
        bytesSent: 0,
      };
      file.status = Dropzone.QUEUED;

      // Update visual state
      this.setFileStatus(file, "uploading");

      // Reset progress bar
      $(file.previewElement).find(".dz-upload").css("width", "0%");

      // Re-queue the file for upload by processing it
      dropzone.processFile(file);
    },

    /**
     * Show clear success button if there are successful uploads.
     */
    showClearSuccessButton: function ($container, dropzone) {
      const self = this;
      let successCount = 0;
      let errorCount = 0;

      $(dropzone.files).each(function () {
        if (this.uploadStatus === "success") {
          successCount++;
        } else if (this.uploadStatus === "error") {
          errorCount++;
        }
      });

      // Find the dropzone container
      const $dropzoneContainer = $container.find(".media-drop-dropzone");

      // Remove all existing clear buttons anywhere in the container
      $container.find(".dz-clear-success-button").remove();

      if (successCount > 0) {
        const $clearBtn = $("<button>", {
          type: "button",
          class: "dz-clear-success-button button button--primary",
          text: Drupal.t("Clear completed uploads") + " (" + successCount + ")",
        }).on("click", function (e) {
          e.preventDefault();
          $(dropzone.files).each(function () {
            if (this.uploadStatus === "success") {
              dropzone.removeFile(this);
            }
          });
          // Call showClearSuccessButton again to hide the button
          self.showClearSuccessButton($container, dropzone);
          if (typeof Drupal.announce === "function") {
            Drupal.announce(Drupal.t("Completed uploads cleared"));
          }
        });

        $dropzoneContainer.after($clearBtn);
      }
    },

    triggerNotification: function ($container, config) {
      const userName = $("#user-name-input", $container).val().trim();
      const folder = $("#folder-select", $container).val();

      $.ajax({
        url: config.trigger_notification_url,
        method: "POST",
        data: {
          user_name: userName,
          subfolder: folder,
        },
        success: function (response) {
          // Notification email has been sent after all uploads completed.
          console.log("Notification triggered");
        },
        error: function (xhr) {
          console.error("Error triggering notification");
        },
      });
    },

    createFolder: function (config, $container) {
      const userName = $("#user-name-input", $container).val().trim();
      const folderName = $("#new-folder-name", $container).val().trim();

      if (!userName) {
        alert(Drupal.t("Please save your name first."));
        return;
      }

      if (!folderName) {
        alert(Drupal.t("Please enter a folder name."));
        return;
      }

      $.ajax({
        url: config.create_folder_url,
        method: "POST",
        data: {
          user_name: userName,
          folder_name: folderName,
        },
        success: function (response) {
          if (response.success) {
            const $select = $("#folder-select", $container);
            $select.append(
              $("<option>", {
                value: response.safe_folder_name,
                text: folderName,
              })
            );
            $select.val(response.safe_folder_name);
            $("#new-folder-form", $container).hide();
            $("#new-folder-name", $container).val("");
            if (typeof Drupal.announce === "function") {
              Drupal.announce(Drupal.t("Folder created"));
            }
          }
        },
        error: function (xhr) {
          alert(Drupal.t("Error creating folder"));
        },
      });
    },

    loadUserMedia: function (config) {
      $.ajax({
        url: config.list_media_url,
        method: "GET",
        success: function (response) {
          if (response.media) {
            const $gallery = $("#media-gallery");
            $gallery.empty();

            if (response.media.length === 0) {
              $gallery.html("<p>" + Drupal.t("No media dropped yet.") + "</p>");
              return;
            }

            response.media.forEach(function (media) {
              const $item = $("<div>", { class: "media-item" });

              if (media.thumbnail) {
                $item.append(
                  $("<img>", { src: media.thumbnail, alt: media.name })
                );
              }

              $item.append(
                $("<div>", { class: "media-name", text: media.name })
              );

              if (media.subfolder) {
                $item.append(
                  $("<div>", { class: "media-folder", text: media.subfolder })
                );
              }

              if (config.can_delete) {
                const $deleteBtn = $("<button>", {
                  class: "button button--danger button--small",
                  text: Drupal.t("Delete"),
                }).on("click", function () {
                  if (
                    confirm(
                      Drupal.t("Are you sure you want to delete this media?")
                    )
                  ) {
                    const deleteUrl = config.delete_media_url.replace(
                      "__MEDIA_ID__",
                      media.id
                    );
                    $.ajax({
                      url: deleteUrl,
                      method: "POST", // POST instead of DELETE for compatibility
                      success: function () {
                        $item.remove();
                        if (typeof Drupal.announce === "function") {
                          Drupal.announce(Drupal.t("Media deleted"));
                        }
                      },
                      error: function (xhr) {
                        alert(Drupal.t("Error during deletion"));
                      },
                    });
                  }
                });
                $item.append($deleteBtn);
              }

              $gallery.append($item);
            });
          }
        },
      });
    },

    loadUserFolders: function (config, userName) {
      if (!userName) {
        return; // Cannot load folders without a user name.
      }
      let listFoldersUrl = config.list_folders_url;
      // Pass user_name for anonymous users who have it in localStorage.
      if (config.is_anonymous) {
        listFoldersUrl +=
          (listFoldersUrl.indexOf("?") === -1 ? "?" : "&") +
          "user_name=" +
          encodeURIComponent(userName);
      }

      $.ajax({
        url: listFoldersUrl,
        method: "GET",
        success: function (response) {
          if (response.folders && response.folders.length > 0) {
            const $select = $("#folder-select");
            response.folders.forEach(function (folder) {
              $select.append(
                $("<option>", {
                  value: folder.safe_name,
                  text: folder.name,
                })
              );
            });
          }
        },
        error: function (xhr) {
          console.error("Error loading user folders.");
        },
      });
    },
  };
})(jQuery, Drupal, drupalSettings, once);
