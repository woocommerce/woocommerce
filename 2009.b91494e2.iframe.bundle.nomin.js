"use strict";
(self["webpackChunk_woocommerce_storybook"] = self["webpackChunk_woocommerce_storybook"] || []).push([[2009],{

/***/ "../../packages/js/onboarding/src/components/Loader/index.ts"
(__unused_webpack_module, __webpack_exports__, __webpack_require__) {


// EXPORTS
__webpack_require__.d(__webpack_exports__, {
  a: () => (/* reexport */ Loader)
});

// EXTERNAL MODULE: ../../node_modules/.pnpm/clsx@2.1.1/node_modules/clsx/dist/clsx.mjs
var clsx = __webpack_require__("../../node_modules/.pnpm/clsx@2.1.1/node_modules/clsx/dist/clsx.mjs");
// EXTERNAL MODULE: ../../node_modules/.pnpm/react@18.3.1/node_modules/react/index.js
var react = __webpack_require__("../../node_modules/.pnpm/react@18.3.1/node_modules/react/index.js");
// EXTERNAL MODULE: ../../node_modules/.pnpm/react@18.3.1/node_modules/react/jsx-runtime.js
var jsx_runtime = __webpack_require__("../../node_modules/.pnpm/react@18.3.1/node_modules/react/jsx-runtime.js");
;// ../../packages/js/onboarding/src/components/Loader/ProgressBar.tsx

/**
 * External dependencies
 */

const ProgressBar_ProgressBar = ({
  className = '',
  percent = 0,
  color = '#674399',
  bgcolor = 'var(--wp-admin-theme-color)'
}) => {
  const containerStyles = {
    backgroundColor: bgcolor
  };
  const fillerStyles = {
    backgroundColor: color,
    width: `${percent}%`,
    display: percent === 0 ? 'none' : 'inherit'
  };
  return /*#__PURE__*/(0,jsx_runtime.jsx)("div", {
    className: `woocommerce-onboarding-progress-bar ${className}`,
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("div", {
      className: "woocommerce-onboarding-progress-bar__container",
      style: containerStyles,
      children: /*#__PURE__*/(0,jsx_runtime.jsx)("div", {
        className: "woocommerce-onboarding-progress-bar__filler",
        style: fillerStyles
      })
    })
  });
};
/* harmony default export */ const Loader_ProgressBar = (ProgressBar_ProgressBar);
try {
    // @ts-ignore
    ProgressBar_ProgressBar.displayName = "ProgressBar";
    // @ts-ignore
    ProgressBar_ProgressBar.__docgenInfo = { "description": "", "displayName": "ProgressBar", "props": { "className": { "defaultValue": { value: "" }, "description": "Component classname", "name": "className", "required": false, "type": { "name": "string" } }, "percent": { "defaultValue": { value: "0" }, "description": "Progress percentage (0 to 100)", "name": "percent", "required": false, "type": { "name": "number" } }, "color": { "defaultValue": { value: "#674399" }, "description": "Color of the progress bar", "name": "color", "required": false, "type": { "name": "string" } }, "bgcolor": { "defaultValue": { value: "var(--wp-admin-theme-color)" }, "description": "Background color of the progress container", "name": "bgcolor", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/ProgressBar.tsx#ProgressBar"] = { docgenInfo: ProgressBar_ProgressBar.__docgenInfo, name: "ProgressBar", path: "../../packages/js/onboarding/src/components/Loader/ProgressBar.tsx#ProgressBar" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/Loader/Loader.tsx
/**
 * External dependencies
 */


/**
 * Internal dependencies
 */


const Loader = ({
  children,
  className
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)("div", {
    className: (0,clsx/* default */.A)('woocommerce-onboarding-loader', className),
    children: children
  });
};
Loader.Layout = ({
  children,
  className
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)("div", {
    className: (0,clsx/* default */.A)('woocommerce-onboarding-loader-wrapper', className),
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("div", {
      className: (0,clsx/* default */.A)('woocommerce-onboarding-loader-container', className),
      children: children
    })
  });
};
Loader.Illustration = ({
  children
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)(jsx_runtime.Fragment, {
    children: children
  });
};
Loader.Title = ({
  children,
  className
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)("h1", {
    className: (0,clsx/* default */.A)('woocommerce-onboarding-loader__title', className),
    children: children
  });
};
Loader.ProgressBar = ({
  progress,
  className
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)(Loader_ProgressBar, {
    className: (0,clsx/* default */.A)('progress-bar', className),
    percent: progress ?? 0,
    color: 'var(--wp-admin-theme-color)',
    bgcolor: '#E0E0E0'
  });
};
Loader.Subtext = ({
  children,
  className
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)("p", {
    className: (0,clsx/* default */.A)('woocommerce-onboarding-loader__paragraph', className),
    children: children
  });
};
const LoaderSequence = ({
  interval,
  shouldLoop = true,
  children,
  onChange = () => {}
}) => {
  const [index, setIndex] = (0,react.useState)(0);
  const childCount = react.Children.count(children);
  (0,react.useEffect)(() => {
    const rotateInterval = setInterval(() => {
      setIndex(prevIndex => {
        const nextIndex = prevIndex + 1;
        if (shouldLoop) {
          const updatedIndex = nextIndex % childCount;
          onChange(updatedIndex);
          return updatedIndex;
        }
        if (nextIndex < childCount) {
          onChange(nextIndex);
          return nextIndex;
        }
        clearInterval(rotateInterval);
        return prevIndex;
      });
    }, interval);
    return () => clearInterval(rotateInterval);
  }, [interval, children, shouldLoop, childCount]);
  const childToDisplay = react.Children.toArray(children)[index];
  return /*#__PURE__*/(0,jsx_runtime.jsx)(jsx_runtime.Fragment, {
    children: childToDisplay
  });
};
Loader.Sequence = LoaderSequence; // eslint rule-of-hooks can't handle the compound component definition directly
try {
    // @ts-ignore
    Loader.displayName = "Loader";
    // @ts-ignore
    Loader.__docgenInfo = { "description": "", "displayName": "Loader", "props": { "className": { "defaultValue": null, "description": "", "name": "className", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader"] = { docgenInfo: Loader.__docgenInfo, name: "Loader", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Layout.displayName = "Loader.Layout";
    // @ts-ignore
    Layout.__docgenInfo = { "description": "", "displayName": "Loader.Layout", "props": { "className": { "defaultValue": null, "description": "", "name": "className", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Layout"] = { docgenInfo: Loader.Layout.__docgenInfo, name: "Loader.Layout", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Layout" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Illustration.displayName = "Loader.Illustration";
    // @ts-ignore
    Illustration.__docgenInfo = { "description": "", "displayName": "Loader.Illustration", "props": {} };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Illustration"] = { docgenInfo: Loader.Illustration.__docgenInfo, name: "Loader.Illustration", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Illustration" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Title.displayName = "Loader.Title";
    // @ts-ignore
    Title.__docgenInfo = { "description": "", "displayName": "Loader.Title", "props": { "className": { "defaultValue": null, "description": "", "name": "className", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Title"] = { docgenInfo: Loader.Title.__docgenInfo, name: "Loader.Title", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Title" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    ProgressBar.displayName = "Loader.ProgressBar";
    // @ts-ignore
    ProgressBar.__docgenInfo = { "description": "", "displayName": "Loader.ProgressBar", "props": { "progress": { "defaultValue": null, "description": "", "name": "progress", "required": true, "type": { "name": "number" } }, "className": { "defaultValue": null, "description": "", "name": "className", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.ProgressBar"] = { docgenInfo: Loader.ProgressBar.__docgenInfo, name: "Loader.ProgressBar", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.ProgressBar" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Subtext.displayName = "Loader.Subtext";
    // @ts-ignore
    Subtext.__docgenInfo = { "description": "", "displayName": "Loader.Subtext", "props": { "className": { "defaultValue": null, "description": "", "name": "className", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Subtext"] = { docgenInfo: Loader.Subtext.__docgenInfo, name: "Loader.Subtext", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Subtext" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Sequence.displayName = "Loader.Sequence";
    // @ts-ignore
    Sequence.__docgenInfo = { "description": "", "displayName": "Loader.Sequence", "props": { "interval": { "defaultValue": null, "description": "", "name": "interval", "required": true, "type": { "name": "number" } }, "shouldLoop": { "defaultValue": { value: "true" }, "description": "", "name": "shouldLoop", "required": false, "type": { "name": "boolean" } }, "onChange": { "defaultValue": { value: "() => {}" }, "description": "", "name": "onChange", "required": false, "type": { "name": "((index: number) => void)" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Sequence"] = { docgenInfo: Loader.Sequence.__docgenInfo, name: "Loader.Sequence", path: "../../packages/js/onboarding/src/components/Loader/Loader.tsx#Loader.Sequence" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/Loader/index.ts


/***/ },

/***/ "../../packages/js/onboarding/src/index.ts"
(__unused_webpack_module, __webpack_exports__, __webpack_require__) {


// EXPORTS
__webpack_require__.d(__webpack_exports__, {
  aH: () => (/* reexport */ Loader/* Loader */.a),
  b$: () => (/* reexport */ findCountryOption),
  JJ: () => (/* reexport */ getCountry)
});

// UNUSED EXPORTS: RecommendedRibbon, SetupRequired, WCPayBanner, WCPayBannerBody, WCPayBannerFooter, WCPayBannerImage, WCPayBannerImageCut, WCPayBannerText, WCPayBenefits, WooOnboardingTask, WooOnboardingTaskListHeader, WooOnboardingTaskListItem, WooPaymentGatewayConfigure, WooPaymentGatewaySetup, WooPaymentsMethodsLogos, accessTaskReferralStorage, createStorageUtils

// EXTERNAL MODULE: ../../node_modules/.pnpm/react@18.3.1/node_modules/react/jsx-runtime.js
var jsx_runtime = __webpack_require__("../../node_modules/.pnpm/react@18.3.1/node_modules/react/jsx-runtime.js");
;// ../../packages/js/onboarding/src/components/WCPayBanner/WCPayBannerImage.tsx
/* unused harmony import specifier */ var _jsxs;
/* unused harmony import specifier */ var _jsx;

/**
 * External dependencies
 */

const WCPayBannerImage = () => /*#__PURE__*/_jsxs("svg", {
  width: "294",
  height: "275",
  viewBox: "0 0 294 275",
  fill: "none",
  xmlns: "http://www.w3.org/2000/svg",
  children: [/*#__PURE__*/_jsxs("g", {
    clipPath: "url(#clip0_255_63852)",
    children: [/*#__PURE__*/_jsx("path", {
      d: "M0.5 10C0.5 4.47716 4.97715 0 10.5 0H725.5C731.023 0 735.5 4.47715 735.5 10V332H0.5V10Z",
      fill: "#F6F7F7"
    }), /*#__PURE__*/_jsx("circle", {
      cx: "17.5",
      cy: "14",
      r: "5",
      fill: "#D94F4F"
    }), /*#__PURE__*/_jsx("circle", {
      cx: "35.5",
      cy: "14",
      r: "5",
      fill: "#F0B849"
    }), /*#__PURE__*/_jsx("circle", {
      cx: "53.5",
      cy: "14",
      r: "5",
      fill: "#4AB866"
    }), /*#__PURE__*/_jsx("rect", {
      x: "3.5",
      y: "28",
      width: "287",
      height: "304",
      fill: "white"
    }), /*#__PURE__*/_jsx("line", {
      x1: "27.5",
      y1: "95.5",
      x2: "270.5",
      y2: "95.5",
      stroke: "#DCDCDE"
    }), /*#__PURE__*/_jsx("line", {
      x1: "49.5",
      y1: "157.5",
      x2: "253.5",
      y2: "157.5",
      stroke: "#DCDCDE"
    }), /*#__PURE__*/_jsx("line", {
      x1: "49.5",
      y1: "198.5",
      x2: "253.5",
      y2: "198.5",
      stroke: "#DCDCDE"
    }), /*#__PURE__*/_jsx("rect", {
      x: "28",
      y: "116.5",
      width: "242",
      height: "127",
      rx: "9.5",
      stroke: "#DCDCDE"
    }), /*#__PURE__*/_jsx("path", {
      d: "M50.3984 135.954V143H52.8154C54.9102 143 56.1406 141.696 56.1406 139.475C56.1406 137.258 54.9053 135.954 52.8154 135.954H50.3984ZM51.2773 136.745H52.7568C54.3193 136.745 55.2422 137.761 55.2422 139.484C55.2422 141.203 54.3291 142.209 52.7568 142.209H51.2773V136.745ZM61.043 141.638C60.8232 142.102 60.3643 142.351 59.6855 142.351C58.792 142.351 58.2109 141.691 58.167 140.651V140.612H61.9512V140.29C61.9512 138.654 61.0869 137.644 59.666 137.644C58.2207 137.644 57.293 138.718 57.293 140.373C57.293 142.038 58.2061 143.093 59.666 143.093C60.8184 143.093 61.6387 142.536 61.8828 141.638H61.043ZM59.6562 138.386C60.4912 138.386 61.0479 139.001 61.0674 139.934H58.167C58.2305 139.001 58.8164 138.386 59.6562 138.386ZM65.833 137.644C65.1152 137.644 64.4854 138.01 64.1484 138.615H64.0703V137.736H63.2695V144.758H64.1094V142.209H64.1875C64.4756 142.766 65.0811 143.093 65.833 143.093C67.1709 143.093 68.0449 142.014 68.0449 140.368C68.0449 138.713 67.1758 137.644 65.833 137.644ZM65.6328 142.336C64.6855 142.336 64.085 141.574 64.085 140.368C64.085 139.157 64.6855 138.4 65.6377 138.4C66.5996 138.4 67.1758 139.138 67.1758 140.368C67.1758 141.599 66.5996 142.336 65.6328 142.336ZM71.5264 143.093C73.0254 143.093 73.9531 142.058 73.9531 140.368C73.9531 138.674 73.0254 137.644 71.5264 137.644C70.0273 137.644 69.0996 138.674 69.0996 140.368C69.0996 142.058 70.0273 143.093 71.5264 143.093ZM71.5264 142.336C70.5303 142.336 69.9688 141.613 69.9688 140.368C69.9688 139.118 70.5303 138.4 71.5264 138.4C72.5225 138.4 73.084 139.118 73.084 140.368C73.084 141.613 72.5225 142.336 71.5264 142.336ZM75.1494 139.177C75.1494 139.938 75.5986 140.363 76.585 140.603L77.4883 140.822C78.0498 140.959 78.3232 141.203 78.3232 141.564C78.3232 142.048 77.8154 142.385 77.1074 142.385C76.4336 142.385 76.0137 142.102 75.8721 141.657H75.0078C75.1006 142.531 75.9062 143.093 77.0781 143.093C78.2744 143.093 79.1875 142.443 79.1875 141.501C79.1875 140.744 78.709 140.314 77.7178 140.075L76.9072 139.88C76.2871 139.729 75.9941 139.504 75.9941 139.143C75.9941 138.674 76.4824 138.356 77.1074 138.356C77.7422 138.356 78.1523 138.635 78.2646 139.055H79.0947C78.9824 138.19 78.2158 137.644 77.1123 137.644C75.9941 137.644 75.1494 138.303 75.1494 139.177ZM80.9453 136.721C81.2676 136.721 81.5312 136.457 81.5312 136.135C81.5312 135.812 81.2676 135.549 80.9453 135.549C80.623 135.549 80.3594 135.812 80.3594 136.135C80.3594 136.457 80.623 136.721 80.9453 136.721ZM80.5254 143H81.3652V137.736H80.5254V143ZM83.3184 136.374V137.736H82.4688V138.439H83.3184V141.633C83.3184 142.639 83.7529 143.039 84.8369 143.039C85.0029 143.039 85.1641 143.02 85.3301 142.99V142.282C85.1738 142.297 85.0908 142.302 84.9395 142.302C84.3926 142.302 84.1582 142.038 84.1582 141.418V138.439H85.3301V137.736H84.1582V136.374H83.3184Z",
      fill: "#2C3338"
    }), /*#__PURE__*/_jsx("path", {
      d: "M126.459 143.708H127.045V142.863C128.197 142.775 129.154 142.136 129.154 140.959C129.154 139.934 128.451 139.416 127.196 139.113L127.045 139.079V136.857C127.704 136.94 128.173 137.326 128.236 137.985H129.086C129.052 136.906 128.173 136.193 127.045 136.091V135.246H126.459V136.096C125.302 136.198 124.477 136.892 124.477 137.941C124.477 138.903 125.131 139.445 126.347 139.738L126.459 139.768V142.097C125.614 142.004 125.238 141.54 125.15 140.93H124.301C124.335 142.067 125.297 142.756 126.459 142.858V143.708ZM125.326 137.883C125.326 137.409 125.717 136.96 126.459 136.862V138.938C125.619 138.732 125.326 138.361 125.326 137.883ZM127.074 139.914C128.041 140.148 128.305 140.49 128.305 141.027C128.305 141.589 127.953 142.033 127.045 142.102V139.909L127.074 139.914ZM132.25 139.753H133.124C134.115 139.753 134.726 140.261 134.726 141.076C134.726 141.867 134.066 142.399 133.139 142.399C132.23 142.399 131.596 141.926 131.518 141.184H130.668C130.731 142.38 131.718 143.166 133.148 143.166C134.55 143.166 135.629 142.282 135.629 141.101C135.629 140.119 135.023 139.499 134.11 139.353V139.274C134.833 139.064 135.36 138.503 135.365 137.653C135.37 136.667 134.569 135.788 133.178 135.788C131.752 135.788 130.878 136.633 130.79 137.78H131.645C131.718 136.989 132.27 136.555 133.119 136.555C133.969 136.555 134.472 137.092 134.472 137.751C134.472 138.483 133.896 139.001 133.085 139.001H132.25V139.753ZM139.384 143.166C140.824 143.166 141.806 142.17 141.806 140.72C141.806 139.323 140.829 138.396 139.647 138.396C138.944 138.396 138.422 138.61 138.08 139.035H138.002L138.222 136.74H141.444V135.954H137.533L137.128 139.982H137.953C138.231 139.46 138.759 139.152 139.428 139.152C140.316 139.152 140.927 139.792 140.927 140.744C140.927 141.73 140.316 142.395 139.394 142.395C138.563 142.395 137.958 141.892 137.88 141.14H137.016C137.094 142.346 138.051 143.166 139.384 143.166ZM143.188 137.941H144.037C144.037 137.106 144.599 136.555 145.443 136.555C146.273 136.555 146.776 137.111 146.776 137.858C146.776 138.479 146.513 138.845 145.614 139.816L143.231 142.395V143H147.792V142.209H144.452V142.131L146.054 140.476C147.323 139.162 147.675 138.576 147.675 137.766C147.675 136.623 146.732 135.788 145.502 135.788C144.154 135.788 143.188 136.687 143.188 137.941ZM149.828 143.049C150.18 143.049 150.463 142.761 150.463 142.414C150.463 142.062 150.18 141.779 149.828 141.779C149.481 141.779 149.193 142.062 149.193 142.414C149.193 142.761 149.481 143.049 149.828 143.049ZM153.959 143.161C155.683 143.161 156.669 141.774 156.669 139.353C156.669 136.955 155.536 135.788 154.018 135.788C152.572 135.788 151.547 136.799 151.547 138.215C151.547 139.582 152.519 140.573 153.861 140.573C154.701 140.573 155.39 140.173 155.736 139.489H155.814C155.766 141.364 155.116 142.38 153.969 142.38C153.275 142.38 152.738 141.994 152.553 141.359H151.649C151.869 142.468 152.763 143.161 153.959 143.161ZM154.018 139.812C153.085 139.812 152.436 139.147 152.436 138.186C152.436 137.263 153.124 136.56 154.027 136.56C154.931 136.56 155.619 137.272 155.619 138.215C155.619 139.147 154.95 139.812 154.018 139.812ZM160.336 143.161C162.06 143.161 163.046 141.774 163.046 139.353C163.046 136.955 161.913 135.788 160.395 135.788C158.949 135.788 157.924 136.799 157.924 138.215C157.924 139.582 158.896 140.573 160.238 140.573C161.078 140.573 161.767 140.173 162.113 139.489H162.191C162.143 141.364 161.493 142.38 160.346 142.38C159.652 142.38 159.115 141.994 158.93 141.359H158.026C158.246 142.468 159.14 143.161 160.336 143.161ZM160.395 139.812C159.462 139.812 158.812 139.147 158.812 138.186C158.812 137.263 159.501 136.56 160.404 136.56C161.308 136.56 161.996 137.272 161.996 138.215C161.996 139.147 161.327 139.812 160.395 139.812Z",
      fill: "#2C3338"
    }), /*#__PURE__*/_jsx("rect", {
      x: "196",
      y: "132",
      width: "43",
      height: "14",
      rx: "7",
      fill: "#B8E6BF"
    }), /*#__PURE__*/_jsx("path", {
      d: "M209.719 136.363V142H210.422V139.988H211.84C212.898 139.988 213.652 139.242 213.652 138.188C213.652 137.113 212.914 136.363 211.848 136.363H209.719ZM210.422 136.988H211.664C212.48 136.988 212.93 137.414 212.93 138.188C212.93 138.934 212.465 139.363 211.664 139.363H210.422V136.988ZM215.734 142.074C216.297 142.074 216.758 141.828 217.031 141.379H217.094V142H217.734V139.117C217.734 138.242 217.16 137.715 216.133 137.715C215.234 137.715 214.57 138.16 214.48 138.836H215.16C215.254 138.504 215.605 138.312 216.109 138.312C216.738 138.312 217.062 138.598 217.062 139.117V139.5L215.848 139.574C214.867 139.633 214.312 140.066 214.312 140.82C214.312 141.59 214.918 142.074 215.734 142.074ZM215.859 141.484C215.371 141.484 215.008 141.234 215.008 140.805C215.008 140.383 215.289 140.16 215.93 140.117L217.062 140.043V140.43C217.062 141.031 216.551 141.484 215.859 141.484ZM219.328 136.977C219.586 136.977 219.797 136.766 219.797 136.508C219.797 136.25 219.586 136.039 219.328 136.039C219.07 136.039 218.859 136.25 218.859 136.508C218.859 136.766 219.07 136.977 219.328 136.977ZM218.992 142H219.664V137.789H218.992V142ZM222.504 142.074C223.086 142.074 223.586 141.797 223.852 141.328H223.914V142H224.555V136.117H223.883V138.453H223.824C223.586 137.992 223.09 137.715 222.504 137.715C221.434 137.715 220.734 138.574 220.734 139.895C220.734 141.219 221.426 142.074 222.504 142.074ZM222.66 138.32C223.422 138.32 223.898 138.93 223.898 139.895C223.898 140.867 223.426 141.469 222.66 141.469C221.891 141.469 221.43 140.879 221.43 139.895C221.43 138.914 221.895 138.32 222.66 138.32Z",
      fill: "#00450C"
    }), /*#__PURE__*/_jsx("rect", {
      x: "192.5",
      y: "173",
      width: "50",
      height: "10",
      rx: "5",
      fill: "#B8E6BF"
    }), /*#__PURE__*/_jsx("rect", {
      x: "49.5",
      y: "174",
      width: "50",
      height: "8",
      rx: "2",
      fill: "#DCDCDE"
    }), /*#__PURE__*/_jsx("rect", {
      x: "132.5",
      y: "170",
      width: "22.7796",
      height: "16",
      rx: "4",
      fill: "#F6F7F7"
    }), /*#__PURE__*/_jsx("path", {
      d: "M143.507 182.856C144.227 182.856 144.869 182.747 145.435 182.528C146.004 182.305 146.451 181.981 146.774 181.558C147.103 181.129 147.267 180.612 147.267 180.006V179.992C147.267 179.24 147.025 178.659 146.542 178.249C146.063 177.839 145.357 177.529 144.423 177.319L143.404 177.094C142.853 176.966 142.454 176.809 142.208 176.622C141.962 176.435 141.839 176.201 141.839 175.918V175.904C141.839 175.695 141.903 175.508 142.03 175.344C142.158 175.18 142.347 175.05 142.598 174.954C142.848 174.858 143.158 174.811 143.527 174.811C143.855 174.811 144.147 174.861 144.402 174.961C144.658 175.061 144.865 175.209 145.024 175.405C145.184 175.597 145.28 175.836 145.312 176.123L145.318 176.137L147.13 176.13L147.137 176.123C147.114 175.544 146.948 175.043 146.638 174.619C146.332 174.191 145.911 173.86 145.373 173.628C144.84 173.396 144.215 173.279 143.5 173.279C142.816 173.279 142.206 173.391 141.668 173.614C141.13 173.833 140.706 174.15 140.396 174.564C140.087 174.979 139.932 175.476 139.932 176.055V176.068C139.932 176.802 140.169 177.381 140.643 177.805C141.117 178.229 141.8 178.541 142.693 178.741L143.712 178.974C144.332 179.11 144.76 179.27 144.997 179.452C145.239 179.63 145.359 179.878 145.359 180.197V180.211C145.359 180.439 145.291 180.637 145.154 180.806C145.022 180.974 144.822 181.104 144.553 181.195C144.284 181.282 143.944 181.325 143.534 181.325C143.142 181.325 142.812 181.275 142.543 181.175C142.274 181.075 142.062 180.931 141.907 180.744C141.757 180.553 141.659 180.327 141.613 180.067V180.061H139.788L139.781 180.067C139.804 180.664 139.977 181.17 140.301 181.585C140.629 182 141.069 182.316 141.62 182.535C142.176 182.749 142.805 182.856 143.507 182.856ZM143.151 183.971H143.938V172.145H143.151V183.971Z",
      fill: "#C3C4C7"
    }), /*#__PURE__*/_jsx("rect", {
      x: "192.5",
      y: "214",
      width: "50",
      height: "10",
      rx: "5",
      fill: "#B8E6BF"
    }), /*#__PURE__*/_jsx("rect", {
      x: "49.5",
      y: "215",
      width: "50",
      height: "8",
      rx: "2",
      fill: "#DCDCDE"
    }), /*#__PURE__*/_jsx("rect", {
      x: "132.5",
      y: "211",
      width: "22.7796",
      height: "16",
      rx: "4",
      fill: "#F6F7F7"
    }), /*#__PURE__*/_jsx("path", {
      d: "M145.879 223.856C146.143 223.856 146.403 223.847 146.658 223.829C146.913 223.806 147.13 223.774 147.308 223.733V222.072C147.139 222.104 146.927 222.129 146.672 222.147C146.417 222.161 146.177 222.168 145.954 222.168C145.444 222.168 144.983 222.106 144.573 221.983C144.168 221.856 143.819 221.664 143.527 221.409C143.24 221.149 143.019 220.826 142.864 220.438C142.709 220.051 142.632 219.595 142.632 219.071V219.064C142.632 218.545 142.707 218.091 142.857 217.704C143.012 217.317 143.233 216.995 143.521 216.74C143.812 216.48 144.159 216.287 144.56 216.159C144.961 216.027 145.41 215.961 145.906 215.961C146.148 215.961 146.392 215.972 146.638 215.995C146.884 216.018 147.098 216.048 147.28 216.084V214.437C147.103 214.386 146.879 214.348 146.61 214.32C146.341 214.293 146.082 214.279 145.831 214.279C145.065 214.279 144.364 214.38 143.726 214.58C143.092 214.781 142.543 215.081 142.078 215.482C141.613 215.883 141.253 216.382 140.998 216.979C140.747 217.576 140.622 218.269 140.622 219.058V219.064C140.622 219.857 140.747 220.555 140.998 221.156C141.253 221.753 141.613 222.252 142.078 222.653C142.548 223.05 143.104 223.351 143.746 223.556C144.389 223.756 145.1 223.856 145.879 223.856ZM139.46 220.425H146.542V219.639H139.46V220.425ZM139.46 218.531H146.542V217.745H139.46V218.531Z",
      fill: "#C3C4C7"
    }), /*#__PURE__*/_jsx("path", {
      fill: "#7F54B3",
      fillRule: "evenodd",
      d: "M33.24 50.42H62.2a3.32 3.32 0 0 1 3.31 3.31v11.05a3.32 3.32 0 0 1-3.3 3.3H51.8l1.43 3.5-6.28-3.5H33.23a3.32 3.32 0 0 1-3.3-3.3V53.73c0-1.82 1.48-3.3 3.31-3.3Z",
      clipRule: "evenodd"
    }), /*#__PURE__*/_jsx("path", {
      fill: "#fff",
      d: "M31.72 53.42c.23-.27.55-.44.91-.45.74-.05 1.16.3 1.27 1.04.45 3.03.94 5.61 1.46 7.73l3.19-6.06c.3-.55.65-.84 1.1-.87.63-.04 1.03.36 1.19 1.23.3 1.7.76 3.36 1.37 4.96.39-3.68 1.02-6.36 1.92-8 .18-.38.54-.62.96-.64.33-.03.66.07.91.29.26.2.42.5.44.84.02.24-.03.49-.14.7-.56 1.05-1.03 2.8-1.4 5.24-.36 2.36-.5 4.22-.4 5.54.03.33-.03.66-.17.95-.14.3-.45.51-.78.53-.38.03-.76-.15-1.14-.53-1.36-1.39-2.43-3.45-3.22-6.19l-2.1 4.2c-.85 1.64-1.59 2.47-2.2 2.52-.39.03-.72-.3-1-1-.74-1.9-1.54-5.57-2.4-11.03-.07-.35.01-.72.23-1ZM62.96 55.7a3.4 3.4 0 0 0-2.32-1.68 3.77 3.77 0 0 0-.8-.08c-1.38 0-2.52.72-3.4 2.17a7.67 7.67 0 0 0-1.13 4.1c0 1.11.23 2.07.7 2.87a3.4 3.4 0 0 0 2.32 1.69c.26.05.52.08.79.08 1.4 0 2.54-.72 3.41-2.17a7.74 7.74 0 0 0 1.13-4.12c0-1.11-.24-2.06-.7-2.85Zm-1.83 4.04c-.2.95-.57 1.67-1.11 2.16-.42.38-.82.53-1.18.47-.35-.08-.64-.39-.85-.94a3.74 3.74 0 0 1-.26-1.33 4.78 4.78 0 0 1 .87-2.8c.49-.7 1-1 1.52-.89.36.08.64.39.86.94.16.43.25.87.25 1.32 0 .36-.03.72-.1 1.07ZM53.86 55.7a3.4 3.4 0 0 0-2.33-1.68 3.76 3.76 0 0 0-.79-.08c-1.39 0-2.53.72-3.41 2.17a7.67 7.67 0 0 0-1.13 4.1c0 1.11.23 2.07.7 2.87a3.4 3.4 0 0 0 2.32 1.69c.26.05.52.08.79.08 1.4 0 2.54-.72 3.41-2.17a7.84 7.84 0 0 0 1.14-4.12c0-1.12-.23-2.07-.7-2.86Zm-1.84 4.04a3.8 3.8 0 0 1-1.1 2.16c-.43.38-.83.53-1.18.47-.36-.08-.64-.39-.86-.94a3.74 3.74 0 0 1-.25-1.33c0-.36.03-.71.1-1.06.14-.62.4-1.2.77-1.73.48-.7.99-1 1.51-.9.36.08.64.39.86.94.16.43.26.87.26 1.32 0 .36-.04.72-.1 1.07Z"
    }), /*#__PURE__*/_jsx("path", {
      fill: "#000",
      d: "M68.52 54.4h3.36c1.19 0 2.14.27 2.85.84a2.7 2.7 0 0 1 1.07 2.23 2.7 2.7 0 0 1-1.09 2.27c-.72.55-1.73.83-3.02.83h-.47v3.8H68.5v-9.98h.02Zm2.71 1.9v2.35c.61 0 1.07-.1 1.35-.29.29-.19.43-.48.43-.87 0-.44-.14-.74-.42-.9a2.64 2.64 0 0 0-1.36-.29ZM84.24 64.36h-2.82l-.46-1.66h-2.87l-.47 1.66h-2.77l3.17-9.97h3.05l3.17 9.97Zm-3.8-3.46c-.4-1.48-.71-2.9-.91-4.23h-.04c-.21 1.38-.52 2.8-.9 4.23h1.85ZM82.62 54.4h3.04a55.3 55.3 0 0 1 1.47 3.3h.04c.3-.8.79-1.9 1.45-3.3h3.11l-3.2 5.45v4.5h-2.75v-4.5l-3.16-5.46ZM92.58 54.4h3.43c.5 2.15.88 3.99 1.16 5.54l.3-1.54c.11-.6.24-1.19.38-1.76l.53-2.24h3.5l1.36 9.97h-2.7l-.72-6.86-1.67 6.86H96.3l-1.75-6.86-.7 6.86h-2.57l1.29-9.98ZM104.06 54.4h5.5v2.1h-2.78v1.84h2.4v2.07h-2.4v1.82h2.79v2.12h-5.51V54.4ZM110.58 54.4h2.73l3.46 5.74-.1-1.07v-4.68h2.72v9.97h-2.78l-3.38-5.66.07 1.24v4.42h-2.71V54.4h-.01ZM120.1 54.4h6.49v2.27h-1.87v7.7h-2.75v-7.7h-1.85v-2.28h-.01ZM127.7 64.18v-2.33c.86.42 1.58.63 2.17.63.34 0 .61-.07.81-.23.2-.16.3-.37.3-.62 0-.2-.08-.39-.24-.57a4.05 4.05 0 0 0-.82-.63 9 9 0 0 1-2.04-1.66 2.65 2.65 0 0 1-.63-1.73c0-.86.33-1.56.98-2.1a3.8 3.8 0 0 1 2.53-.82c.76 0 1.52.14 2.27.41v2.23a5.08 5.08 0 0 0-1.96-.55c-.34 0-.6.06-.8.2-.19.14-.28.33-.28.57 0 .41.45.88 1.35 1.4.54.32 1.08.75 1.64 1.32a2.68 2.68 0 0 1-.26 4.08c-.72.56-1.63.85-2.74.85-.77-.01-1.53-.16-2.28-.45Z"
    })]
  }), /*#__PURE__*/_jsxs("defs", {
    children: [/*#__PURE__*/_jsx("clipPath", {
      id: "clip0_255_63852",
      children: /*#__PURE__*/_jsx("path", {
        d: "M0.5 0H283.5C289.023 0 293.5 4.47715 293.5 10V275H0.5V0Z",
        fill: "white"
      })
    }), /*#__PURE__*/_jsx("clipPath", {
      id: "clip1_255_63852",
      children: /*#__PURE__*/_jsx("rect", {
        width: "120",
        height: "39.7959",
        fill: "white",
        transform: "translate(27.5 45)"
      })
    })]
  })]
});
;// ../../packages/js/onboarding/src/components/WCPayBanner/WCPayBannerImageCut.tsx
/* unused harmony import specifier */ var WCPayBannerImageCut_jsxs;
/* unused harmony import specifier */ var WCPayBannerImageCut_jsx;

/**
 * External dependencies
 */

const WCPayBannerImageCut = () => /*#__PURE__*/WCPayBannerImageCut_jsxs("svg", {
  width: "310",
  height: "282",
  viewBox: "0 0 307 282",
  fill: "none",
  xmlns: "http://www.w3.org/2000/svg",
  children: [/*#__PURE__*/WCPayBannerImageCut_jsxs("g", {
    filter: "url(#filter0_d_889_14107)",
    children: [/*#__PURE__*/WCPayBannerImageCut_jsx("path", {
      d: "M16 26C16 20.4772 20.4772 16 26 16H309V44H16V26Z",
      fill: "#F2EDFF"
    }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
      d: "M16 44H309V256H26C20.4771 256 16 251.523 16 246V44Z",
      fill: "white"
    })]
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M42.5 115C42.5 109.753 46.7533 105.5 52 105.5H308.5V232.5H52C46.7533 232.5 42.5 228.247 42.5 223V115Z",
    fill: "white",
    stroke: "#DCDCDE"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M64.8545 130V122.954H67.6279C69.7227 122.954 70.9336 124.219 70.9336 126.426V126.436C70.9336 128.711 69.7373 130 67.6279 130H64.8545ZM66.3291 128.784H67.3936C68.6973 128.784 69.4297 127.964 69.4297 126.46V126.45C69.4297 125 68.6729 124.17 67.3936 124.17H66.3291V128.784ZM74.5566 130.112C72.9209 130.112 71.9297 129.043 71.9297 127.319V127.314C71.9297 125.605 72.9307 124.507 74.498 124.507C76.0654 124.507 77.042 125.581 77.042 127.207V127.651H73.3408C73.3555 128.535 73.8291 129.048 74.5859 129.048C75.2109 129.048 75.5576 128.716 75.6553 128.511L75.6699 128.481H76.998L76.9883 128.53C76.8223 129.204 76.1289 130.112 74.5566 130.112ZM74.5225 125.576C73.9023 125.576 73.4434 125.996 73.3555 126.758H75.6748C75.5869 125.977 75.1426 125.576 74.5225 125.576ZM78.209 131.782V124.624H79.6348V125.454H79.7227C80.001 124.878 80.5723 124.536 81.334 124.536C82.6768 124.536 83.5166 125.591 83.5166 127.305V127.314C83.5166 129.043 82.6963 130.083 81.334 130.083C80.5967 130.083 79.9961 129.727 79.7227 129.141H79.6348V131.782H78.209ZM80.8457 128.901C81.5977 128.901 82.0664 128.301 82.0664 127.314V127.305C82.0664 126.318 81.6025 125.718 80.8457 125.718C80.0938 125.718 79.6201 126.318 79.6201 127.305V127.314C79.6201 128.301 80.0986 128.901 80.8457 128.901ZM87.0713 130.112C85.416 130.112 84.4199 129.062 84.4199 127.314V127.305C84.4199 125.571 85.4307 124.507 87.0713 124.507C88.7119 124.507 89.7227 125.566 89.7227 127.305V127.314C89.7227 129.067 88.7266 130.112 87.0713 130.112ZM87.0713 128.994C87.8281 128.994 88.2627 128.374 88.2627 127.314V127.305C88.2627 126.255 87.8232 125.625 87.0713 125.625C86.3145 125.625 85.8799 126.255 85.8799 127.305V127.314C85.8799 128.374 86.3096 128.994 87.0713 128.994ZM93.0234 130.112C91.5635 130.112 90.7334 129.458 90.6309 128.535L90.626 128.516H92.0273L92.0371 128.535C92.1494 128.867 92.4766 129.106 93.0381 129.106C93.585 129.106 93.9561 128.872 93.9561 128.516V128.506C93.9561 128.218 93.7412 128.037 93.1943 127.915L92.2959 127.725C91.2705 127.505 90.7627 127.002 90.7627 126.196V126.191C90.7627 125.181 91.6611 124.507 93.0039 124.507C94.415 124.507 95.1963 125.21 95.2549 126.074V126.094H93.9316L93.9268 126.069C93.8486 125.781 93.5312 125.513 92.999 125.513C92.5059 125.513 92.1543 125.742 92.1543 126.104V126.108C92.1543 126.396 92.3545 126.562 92.9111 126.685L93.8047 126.875C94.8789 127.104 95.3818 127.554 95.3818 128.35V128.354C95.3818 129.419 94.4004 130.112 93.0234 130.112ZM97.2764 123.799C96.8369 123.799 96.4707 123.447 96.4707 123.008C96.4707 122.563 96.8369 122.212 97.2764 122.212C97.7158 122.212 98.0771 122.563 98.0771 123.008C98.0771 123.447 97.7158 123.799 97.2764 123.799ZM96.5586 130V124.624H97.9844V130H96.5586ZM101.651 130.02C100.343 130.02 99.8154 129.595 99.8154 128.55V125.698H98.9854V124.624H99.8154V123.34H101.256V124.624H102.364V125.698H101.256V128.223C101.256 128.706 101.461 128.921 101.944 128.921C102.13 128.921 102.228 128.911 102.364 128.896V129.956C102.188 129.99 101.925 130.02 101.651 130.02Z",
    fill: "#2C3338"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M141.11 130.693V129.893C139.738 129.814 138.742 129.121 138.703 127.905L138.708 127.9H140.012V127.905C140.095 128.403 140.441 128.726 141.11 128.789V127.036L140.783 126.958C139.509 126.67 138.811 126.099 138.811 125.049V125.039C138.811 123.877 139.768 123.145 141.11 123.066V122.246H141.672V123.066C143.024 123.169 143.908 123.94 143.957 125.088L143.952 125.093L142.658 125.098L142.653 125.088C142.585 124.565 142.219 124.253 141.672 124.17V125.869L142.019 125.942C143.352 126.245 144.05 126.782 144.05 127.852V127.861C144.05 129.077 143.059 129.795 141.672 129.888V130.693H141.11ZM140.173 124.941C140.173 125.317 140.451 125.562 141.11 125.737V124.165C140.495 124.233 140.173 124.536 140.173 124.932V124.941ZM142.688 127.998C142.688 127.573 142.429 127.354 141.672 127.163V128.794C142.351 128.73 142.688 128.447 142.688 128.008V127.998ZM148.063 130.156C146.472 130.156 145.422 129.302 145.324 128.042L145.319 127.979H146.73L146.735 128.032C146.799 128.579 147.302 128.97 148.063 128.97C148.815 128.97 149.309 128.55 149.309 127.954V127.944C149.309 127.271 148.806 126.899 147.951 126.899H147.146V125.85H147.932C148.674 125.85 149.152 125.459 149.152 124.888V124.878C149.152 124.292 148.747 123.931 148.054 123.931C147.36 123.931 146.896 124.307 146.838 124.893L146.833 124.937H145.476L145.48 124.878C145.583 123.618 146.574 122.798 148.054 122.798C149.567 122.798 150.544 123.56 150.544 124.683V124.692C150.544 125.571 149.899 126.143 149.074 126.313V126.343C150.124 126.44 150.808 127.046 150.808 128.003V128.013C150.808 129.292 149.709 130.156 148.063 130.156ZM154.792 130.181C153.283 130.181 152.287 129.282 152.204 128.105L152.199 128.037H153.537L153.547 128.071C153.649 128.589 154.133 129.004 154.797 129.004C155.554 129.004 156.081 128.472 156.081 127.715V127.705C156.081 126.953 155.549 126.431 154.802 126.431C154.445 126.431 154.143 126.533 153.908 126.733C153.776 126.841 153.659 126.973 153.581 127.124H152.316L152.644 122.954H157.048V124.126H153.791L153.615 126.133H153.703C153.986 125.659 154.533 125.366 155.207 125.366C156.521 125.366 157.468 126.333 157.468 127.676V127.686C157.468 129.17 156.374 130.181 154.792 130.181ZM158.762 130V129.009L161.032 126.768C162.023 125.806 162.292 125.449 162.292 124.956V124.941C162.292 124.341 161.882 123.921 161.208 123.921C160.52 123.921 160.046 124.38 160.046 125.049V125.073H158.684L158.679 125.054C158.679 123.701 159.733 122.773 161.276 122.773C162.727 122.773 163.742 123.604 163.742 124.819V124.834C163.742 125.635 163.327 126.299 162.043 127.485L160.739 128.701V128.813H163.845V130H158.762ZM166.145 130.122C165.646 130.122 165.285 129.756 165.285 129.272C165.285 128.789 165.646 128.428 166.145 128.428C166.647 128.428 167.004 128.789 167.004 129.272C167.004 129.756 166.647 130.122 166.145 130.122ZM170.783 122.769C172.414 122.769 173.693 123.931 173.693 126.406V126.416C173.693 128.774 172.58 130.176 170.773 130.176C169.411 130.176 168.4 129.37 168.181 128.267L168.171 128.223H169.616L169.631 128.267C169.802 128.706 170.202 129.004 170.769 129.004C171.789 129.004 172.238 128.003 172.292 126.719C172.292 126.67 172.292 126.616 172.292 126.562H172.194C171.94 127.104 171.354 127.593 170.378 127.593C169.006 127.593 168.083 126.616 168.083 125.283V125.273C168.083 123.833 169.196 122.769 170.783 122.769ZM170.783 126.504C171.511 126.504 172.072 125.986 172.072 125.259V125.249C172.072 124.512 171.511 123.94 170.793 123.94C170.08 123.94 169.509 124.502 169.509 125.22V125.229C169.509 125.972 170.046 126.504 170.783 126.504ZM177.619 122.769C179.25 122.769 180.529 123.931 180.529 126.406V126.416C180.529 128.774 179.416 130.176 177.609 130.176C176.247 130.176 175.236 129.37 175.017 128.267L175.007 128.223H176.452L176.467 128.267C176.638 128.706 177.038 129.004 177.604 129.004C178.625 129.004 179.074 128.003 179.128 126.719C179.128 126.67 179.128 126.616 179.128 126.562H179.03C178.776 127.104 178.19 127.593 177.214 127.593C175.842 127.593 174.919 126.616 174.919 125.283V125.273C174.919 123.833 176.032 122.769 177.619 122.769ZM177.619 126.504C178.347 126.504 178.908 125.986 178.908 125.259V125.249C178.908 124.512 178.347 123.94 177.629 123.94C176.916 123.94 176.345 124.502 176.345 125.22V125.229C176.345 125.972 176.882 126.504 177.619 126.504Z",
    fill: "#2C3338"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "210.5",
    y: "119",
    width: "44",
    height: "14",
    rx: "7",
    fill: "#B8E6BF"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M224.184 129V123.363H226.508C227.695 123.363 228.488 124.129 228.488 125.289V125.297C228.488 126.457 227.695 127.223 226.508 127.223H225.363V129H224.184ZM226.219 124.297H225.363V126.301H226.219C226.895 126.301 227.293 125.941 227.293 125.301V125.293C227.293 124.652 226.895 124.297 226.219 124.297ZM230.477 129.066C229.656 129.066 229.074 128.559 229.074 127.777V127.77C229.074 126.996 229.672 126.543 230.742 126.48L231.781 126.418V126.062C231.781 125.691 231.527 125.48 231.059 125.48C230.648 125.48 230.387 125.625 230.297 125.879L230.289 125.895H229.234L229.238 125.859C229.328 125.105 230.039 124.605 231.121 124.605C232.262 124.605 232.906 125.145 232.906 126.062V129H231.781V128.43H231.711C231.492 128.828 231.039 129.066 230.477 129.066ZM230.188 127.707C230.188 128.035 230.465 128.234 230.859 128.234C231.387 128.234 231.781 127.887 231.781 127.434V127.117L230.914 127.172C230.426 127.203 230.188 127.387 230.188 127.699V127.707ZM234.605 124.039C234.254 124.039 233.961 123.758 233.961 123.406C233.961 123.051 234.254 122.77 234.605 122.77C234.957 122.77 235.246 123.051 235.246 123.406C235.246 123.758 234.957 124.039 234.605 124.039ZM234.031 129V124.699H235.172V129H234.031ZM237.855 129.066C236.781 129.066 236.109 128.227 236.109 126.852V126.844C236.109 125.461 236.766 124.629 237.855 124.629C238.445 124.629 238.926 124.918 239.141 125.387H239.211V123.055H240.352V129H239.211V128.332H239.141C238.918 128.797 238.461 129.066 237.855 129.066ZM238.242 128.121C238.848 128.121 239.223 127.645 239.223 126.855V126.848C239.223 126.059 238.844 125.574 238.242 125.574C237.641 125.574 237.27 126.059 237.27 126.844V126.852C237.27 127.645 237.641 128.121 238.242 128.121Z",
    fill: "#00450C"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "207",
    y: "161",
    width: "50",
    height: "8",
    rx: "4",
    fill: "#B8E6BF"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "64",
    y: "161",
    width: "50",
    height: "8",
    rx: "4",
    fill: "#DCDCDE"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "147",
    y: "157",
    width: "22.7796",
    height: "16",
    rx: "4",
    fill: "#F2EDFF"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M158.007 169.856C157.305 169.856 156.676 169.749 156.12 169.535C155.569 169.316 155.129 169 154.801 168.585C154.477 168.17 154.304 167.664 154.281 167.067L154.288 167.061H156.113V167.067C156.159 167.327 156.257 167.553 156.407 167.744C156.562 167.931 156.774 168.075 157.043 168.175C157.312 168.275 157.642 168.325 158.034 168.325C158.444 168.325 158.784 168.282 159.053 168.195C159.322 168.104 159.522 167.974 159.654 167.806C159.791 167.637 159.859 167.439 159.859 167.211V167.197C159.859 166.878 159.739 166.63 159.497 166.452C159.26 166.27 158.832 166.11 158.212 165.974L157.193 165.741C156.3 165.541 155.617 165.229 155.143 164.805C154.669 164.381 154.432 163.802 154.432 163.068V163.055C154.432 162.476 154.587 161.979 154.896 161.564C155.206 161.15 155.63 160.833 156.168 160.614C156.706 160.391 157.316 160.279 158 160.279C158.715 160.279 159.34 160.396 159.873 160.628C160.411 160.86 160.832 161.191 161.138 161.619C161.448 162.043 161.614 162.544 161.637 163.123L161.63 163.13L159.818 163.137L159.812 163.123C159.78 162.836 159.684 162.597 159.524 162.405C159.365 162.209 159.158 162.061 158.902 161.961C158.647 161.861 158.355 161.811 158.027 161.811C157.658 161.811 157.348 161.858 157.098 161.954C156.847 162.05 156.658 162.18 156.53 162.344C156.403 162.508 156.339 162.695 156.339 162.904V162.918C156.339 163.201 156.462 163.435 156.708 163.622C156.954 163.809 157.353 163.966 157.904 164.094L158.923 164.319C159.857 164.529 160.563 164.839 161.042 165.249C161.525 165.659 161.767 166.24 161.767 166.992V167.006C161.767 167.612 161.603 168.129 161.274 168.558C160.951 168.981 160.504 169.305 159.935 169.528C159.369 169.747 158.727 169.856 158.007 169.856ZM157.651 170.971V159.145H158.438V170.971H157.651Z",
    fill: "#720EEC"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "64",
    y: "202",
    width: "50",
    height: "8",
    rx: "4",
    fill: "#DCDCDE"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "207",
    y: "202",
    width: "50",
    height: "8",
    rx: "4",
    fill: "#B8E6BF"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
    x: "147",
    y: "198",
    width: "22.7796",
    height: "16",
    rx: "4",
    fill: "#F2EDFF"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M160.379 210.856C159.6 210.856 158.889 210.756 158.246 210.556C157.604 210.351 157.048 210.05 156.578 209.653C156.113 209.252 155.753 208.753 155.498 208.156C155.247 207.555 155.122 206.857 155.122 206.064V206.058C155.122 205.269 155.247 204.576 155.498 203.979C155.753 203.382 156.113 202.883 156.578 202.482C157.043 202.081 157.592 201.781 158.226 201.58C158.864 201.38 159.565 201.279 160.331 201.279C160.582 201.279 160.841 201.293 161.11 201.32C161.379 201.348 161.603 201.386 161.78 201.437V203.084C161.598 203.048 161.384 203.018 161.138 202.995C160.892 202.972 160.648 202.961 160.406 202.961C159.91 202.961 159.461 203.027 159.06 203.159C158.659 203.287 158.312 203.48 158.021 203.74C157.733 203.995 157.512 204.317 157.357 204.704C157.207 205.091 157.132 205.545 157.132 206.064V206.071C157.132 206.595 157.209 207.051 157.364 207.438C157.519 207.826 157.74 208.149 158.027 208.409C158.319 208.664 158.668 208.856 159.073 208.983C159.483 209.106 159.944 209.168 160.454 209.168C160.677 209.168 160.917 209.161 161.172 209.147C161.427 209.129 161.639 209.104 161.808 209.072V210.733C161.63 210.774 161.413 210.806 161.158 210.829C160.903 210.847 160.643 210.856 160.379 210.856ZM153.96 207.425V206.639H161.042V207.425H153.96ZM153.96 205.531V204.745H161.042V205.531H153.96Z",
    fill: "#720EEC"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M64 144.5H308",
    stroke: "#DCDCDE"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
    d: "M64 185.5H308",
    stroke: "#DCDCDE"
  }), /*#__PURE__*/WCPayBannerImageCut_jsxs("g", {
    clipPath: "url(#clip0_889_14107)",
    children: [/*#__PURE__*/WCPayBannerImageCut_jsx("path", {
      fillRule: "evenodd",
      clipRule: "evenodd",
      d: "M91.1879 70.2312V81.2735H93.0421V77.1182H95.9724C96.7119 77.1182 97.352 76.9637 97.8928 76.6546C98.4336 76.3456 98.8475 75.9317 99.1344 75.413C99.4214 74.8832 99.5649 74.3038 99.5649 73.6747C99.5649 73.0456 99.4214 72.4717 99.1344 71.9529C98.8475 71.4232 98.4336 71.0038 97.8928 70.6947C97.363 70.3857 96.7229 70.2312 95.9724 70.2312H91.1879ZM93.0421 75.4792H95.7241C96.0993 75.4792 96.4304 75.4075 96.7174 75.264C97.0154 75.1095 97.2471 74.8943 97.4127 74.6183C97.5783 74.3424 97.661 74.0279 97.661 73.6747C97.661 73.3215 97.5783 73.007 97.4127 72.731C97.2471 72.4551 97.0154 72.2454 96.7174 72.1019C96.4304 71.9474 96.0993 71.8702 95.7241 71.8702H93.0421V75.4792ZM149.888 80.959C150.23 81.3012 150.732 81.4722 151.394 81.4722C151.77 81.4722 152.09 81.4226 152.355 81.3233C152.619 81.235 152.835 81.1136 153 80.959L152.603 79.7008C152.526 79.7891 152.41 79.8609 152.255 79.9161C152.112 79.9712 151.963 79.9988 151.808 79.9988C151.588 79.9988 151.411 79.9216 151.278 79.7671C151.146 79.6125 151.069 79.4028 151.047 79.138V79.0883V79.0386V74.7343H152.669V73.2774H151.047V71.0921H149.375V73.2774H148.05V74.7343H149.375V79.4525C149.375 80.1037 149.546 80.6059 149.888 80.959ZM155.209 79.8166C154.701 79.5959 154.304 79.331 154.017 79.022L153.239 80.2305C153.647 80.6279 154.144 80.9369 154.729 81.1576C155.325 81.3673 155.965 81.4722 156.649 81.4722C157.344 81.4722 157.935 81.3673 158.421 81.1576C158.917 80.9369 159.292 80.6389 159.546 80.2636C159.811 79.8774 159.944 79.4359 159.944 78.9392C159.944 78.3874 159.8 77.9514 159.513 77.6314C159.226 77.3003 158.884 77.063 158.487 76.9195C158.089 76.765 157.576 76.6105 156.947 76.4559C156.517 76.3566 156.18 76.2683 155.937 76.1911C155.694 76.1138 155.49 76.009 155.325 75.8765C155.17 75.733 155.093 75.5509 155.093 75.3302C155.093 75.0432 155.231 74.8225 155.507 74.668C155.783 74.5024 156.152 74.4196 156.616 74.4196C157.102 74.4196 157.554 74.5079 157.974 74.6845C158.393 74.8611 158.73 75.0929 158.983 75.3799L159.695 74.2044C159.309 73.8623 158.856 73.5919 158.338 73.3932C157.819 73.1835 157.24 73.0787 156.599 73.0787C155.959 73.0787 155.402 73.189 154.927 73.4098C154.453 73.6305 154.094 73.9285 153.851 74.3038C153.608 74.679 153.487 75.1039 153.487 75.5785C153.487 76.0862 153.62 76.4946 153.884 76.8036C154.16 77.1016 154.486 77.3223 154.861 77.4658C155.247 77.6093 155.75 77.7528 156.368 77.8962C156.809 77.9956 157.157 78.0894 157.411 78.1777C157.676 78.266 157.896 78.3874 158.073 78.5419C158.249 78.6854 158.338 78.8785 158.338 79.1213C158.338 79.331 158.272 79.5131 158.139 79.6677C158.018 79.8222 157.841 79.9436 157.609 80.0319C157.378 80.1091 157.102 80.1478 156.782 80.1478C156.252 80.1478 155.728 80.0374 155.209 79.8166ZM140.029 81.2735V73.2773H141.702V74.3683C142.015 74.0384 142.368 73.763 142.761 73.5422C143.302 73.2332 143.92 73.0787 144.615 73.0787C145.366 73.0787 145.923 73.2497 146.287 73.5919C146.652 73.923 146.878 74.2872 146.966 74.6845C147.054 75.0708 147.099 75.4847 147.099 75.9262V81.2735H145.426V76.4891C145.426 76.1359 145.399 75.8268 145.344 75.562C145.3 75.2971 145.162 75.0653 144.93 74.8666C144.698 74.6569 144.345 74.5521 143.87 74.5521C143.363 74.5521 142.91 74.6735 142.513 74.9163C142.187 75.1156 141.916 75.3596 141.702 75.6482V81.2735H140.029ZM132.669 80.959C133.309 81.3011 134.026 81.4722 134.821 81.4722C135.45 81.4722 136.046 81.3728 136.609 81.1742C137.172 80.9755 137.652 80.683 138.049 80.2968L137.288 79.2041C137.001 79.4911 136.648 79.7173 136.228 79.8829C135.82 80.0374 135.406 80.1146 134.986 80.1146C134.413 80.1146 133.927 79.9877 133.53 79.7339C133.132 79.48 132.834 79.1434 132.636 78.724C132.503 78.4433 132.414 78.1453 132.37 77.83H138.596V77.6314V77.4161C138.596 76.5884 138.435 75.8489 138.115 75.1977C137.795 74.5355 137.337 74.0168 136.741 73.6416C136.145 73.2663 135.461 73.0787 134.688 73.0787C133.916 73.0787 133.221 73.2663 132.603 73.6416C131.984 74.0168 131.499 74.5245 131.146 75.1646C130.804 75.7937 130.632 76.4946 130.632 77.2671C130.632 78.0949 130.815 78.8289 131.179 79.469C131.543 80.1091 132.04 80.6058 132.669 80.959ZM136.992 76.638H132.369C132.405 76.3599 132.472 76.095 132.569 75.8434C132.724 75.435 132.978 75.0984 133.331 74.8335C133.684 74.5686 134.131 74.4362 134.672 74.4362C135.246 74.4362 135.704 74.5686 136.046 74.8335C136.399 75.0984 136.648 75.4185 136.791 75.7937C136.897 76.0721 136.964 76.3536 136.992 76.638ZM127.519 76.0255C127.519 75.573 127.408 75.2143 127.188 74.9494C126.978 74.6845 126.658 74.5521 126.227 74.5521C125.83 74.5521 125.46 74.6569 125.118 74.8666C124.776 75.0763 124.5 75.3302 124.29 75.6282V81.2735H122.618V76.0255C122.618 75.573 122.508 75.2143 122.287 74.9494C122.077 74.6845 121.757 74.5521 121.327 74.5521C120.941 74.5521 120.582 74.6569 120.251 74.8666C119.92 75.0763 119.644 75.3302 119.423 75.6282L119.407 75.653V81.2735H117.735V73.2773H119.407V74.3722C119.504 74.2253 119.653 74.0645 119.854 73.8899C120.118 73.6691 120.439 73.4815 120.814 73.327C121.2 73.1615 121.614 73.0787 122.055 73.0787C122.53 73.0787 122.933 73.178 123.264 73.3767C123.595 73.5643 123.843 73.8347 124.009 74.1879C124.072 74.3092 124.124 74.4376 124.166 74.5728C124.4 74.1892 124.745 73.8567 125.201 73.5753C125.731 73.2442 126.327 73.0787 126.989 73.0787C127.463 73.0787 127.861 73.178 128.181 73.3767C128.512 73.5643 128.76 73.8402 128.926 74.2044C129.091 74.5686 129.174 74.9991 129.174 75.4957V81.2735H127.519V76.0255ZM109.987 83.0118C109.855 82.9898 109.75 82.9567 109.673 82.9125L109.408 84.4025C109.54 84.4356 109.7 84.4632 109.888 84.4853C110.076 84.5073 110.258 84.5184 110.434 84.5184C110.843 84.5184 111.207 84.4632 111.527 84.3528C111.847 84.2425 112.134 84.0603 112.388 83.8065C112.642 83.5526 112.857 83.2215 113.033 82.8132V82.7801C113.045 82.7801 113.05 82.7746 113.05 82.7635L116.94 73.2774H115.153L112.769 79.3531L110.385 73.2774H108.613L111.896 81.3634L111.477 82.3331C111.367 82.5869 111.223 82.769 111.047 82.8794C110.87 82.9898 110.65 83.045 110.385 83.045C110.252 83.045 110.12 83.0339 109.987 83.0118ZM103.563 81.4722C102.879 81.4722 102.266 81.3066 101.725 80.9755C101.184 80.6334 100.76 80.1478 100.451 79.5187C100.153 78.8896 100.004 78.1446 100.004 77.2837C100.004 76.4339 100.153 75.6944 100.451 75.0653C100.76 74.4252 101.184 73.934 101.725 73.5919C102.266 73.2497 102.879 73.0787 103.563 73.0787C104.115 73.0787 104.633 73.2166 105.119 73.4926C105.53 73.7167 105.878 74.0198 106.162 74.4019V73.2773H107.818V81.2735H106.162V80.1519C105.876 80.5293 105.528 80.8369 105.119 81.0748C104.644 81.3397 104.126 81.4722 103.563 81.4722ZM106.162 78.894V75.6953C105.987 75.4184 105.722 75.1753 105.367 74.966C104.937 74.7011 104.495 74.5686 104.043 74.5686C103.579 74.5686 103.171 74.6845 102.818 74.9163C102.465 75.1481 102.194 75.4681 102.007 75.8765C101.83 76.2849 101.742 76.7539 101.742 77.2837C101.742 78.0894 101.946 78.7461 102.354 79.2538C102.774 79.7504 103.337 79.9988 104.043 79.9988C104.495 79.9988 104.937 79.8774 105.367 79.6345C105.722 79.4252 105.987 79.1784 106.162 78.894Z",
      fill: "black"
    }), /*#__PURE__*/WCPayBannerImageCut_jsx("path", {
      fillRule: "evenodd",
      clipRule: "evenodd",
      d: "M50.6216 81.4657C51.9079 81.4657 52.9401 80.8305 53.7182 79.3695L55.4492 76.13V78.8772C55.4492 80.497 56.4972 81.4657 58.117 81.4657C59.3874 81.4657 60.3244 80.9099 61.2295 79.3695L65.2155 72.6363C66.0889 71.1595 65.4695 70.0479 63.548 70.0479C62.5158 70.0479 61.8489 70.3813 61.2454 71.5088L58.4981 76.6699V72.0805C58.4981 70.7148 57.8471 70.0479 56.6402 70.0479C55.6874 70.0479 54.9251 70.4607 54.3375 71.6041L51.7491 76.6699V72.1282C51.7491 70.6672 51.1456 70.0479 49.6847 70.0479H46.6992C45.5717 70.0479 45 70.5719 45 71.5406C45 72.5093 45.6034 73.0651 46.6992 73.0651H47.922V78.8613C47.922 80.497 49.0177 81.4657 50.6216 81.4657ZM71.0441 70.0479C67.7887 70.0479 65.2955 72.4775 65.2955 75.7647C65.2955 79.0519 67.8046 81.4657 71.0441 81.4657C74.2837 81.4657 76.761 79.036 76.7769 75.7647C76.7769 72.4775 74.2837 70.0479 71.0441 70.0479ZM71.0441 77.9562C69.8213 77.9562 68.9797 77.0351 68.9797 75.7647C68.9797 74.4943 69.8213 73.5574 71.0441 73.5574C72.2669 73.5574 73.1085 74.4943 73.1085 75.7647C73.1085 77.0351 72.2828 77.9562 71.0441 77.9562ZM77.5862 75.7647C77.5862 72.4775 80.0794 70.0479 83.3189 70.0479C86.5585 70.0479 89.0517 72.4934 89.0517 75.7647C89.0517 79.036 86.5585 81.4657 83.3189 81.4657C80.0794 81.4657 77.5862 79.0519 77.5862 75.7647ZM81.2704 75.7647C81.2704 77.0351 82.0803 77.9562 83.3189 77.9562C84.5417 77.9562 85.3833 77.0351 85.3833 75.7647C85.3833 74.4943 84.5417 73.5574 83.3189 73.5574C82.0961 73.5574 81.2704 74.4943 81.2704 75.7647Z",
      fill: "#873EFF"
    })]
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("circle", {
    cx: "34.2526",
    cy: "30.2526",
    r: "2.25264",
    fill: "#DFD1FB"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("circle", {
    cx: "42.7579",
    cy: "30.2526",
    r: "2.25264",
    fill: "#DFD1FB"
  }), /*#__PURE__*/WCPayBannerImageCut_jsx("circle", {
    cx: "51.2632",
    cy: "30.2526",
    r: "2.25264",
    fill: "#DFD1FB"
  }), /*#__PURE__*/WCPayBannerImageCut_jsxs("defs", {
    children: [/*#__PURE__*/WCPayBannerImageCut_jsxs("filter", {
      id: "filter0_d_889_14107",
      x: "0",
      y: "0",
      width: "325",
      height: "272",
      filterUnits: "userSpaceOnUse",
      colorInterpolationFilters: "sRGB",
      children: [/*#__PURE__*/WCPayBannerImageCut_jsx("feFlood", {
        floodOpacity: "0",
        result: "BackgroundImageFix"
      }), /*#__PURE__*/WCPayBannerImageCut_jsx("feColorMatrix", {
        in: "SourceAlpha",
        type: "matrix",
        values: "0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 127 0",
        result: "hardAlpha"
      }), /*#__PURE__*/WCPayBannerImageCut_jsx("feOffset", {}), /*#__PURE__*/WCPayBannerImageCut_jsx("feGaussianBlur", {
        stdDeviation: "8"
      }), /*#__PURE__*/WCPayBannerImageCut_jsx("feComposite", {
        in2: "hardAlpha",
        operator: "out"
      }), /*#__PURE__*/WCPayBannerImageCut_jsx("feColorMatrix", {
        type: "matrix",
        values: "0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0.08 0"
      }), /*#__PURE__*/WCPayBannerImageCut_jsx("feBlend", {
        mode: "normal",
        in2: "BackgroundImageFix",
        result: "effect1_dropShadow_889_14107"
      }), /*#__PURE__*/WCPayBannerImageCut_jsx("feBlend", {
        mode: "normal",
        in: "SourceGraphic",
        in2: "effect1_dropShadow_889_14107",
        result: "shape"
      })]
    }), /*#__PURE__*/WCPayBannerImageCut_jsx("clipPath", {
      id: "clip0_889_14107",
      children: /*#__PURE__*/WCPayBannerImageCut_jsx("rect", {
        width: "115",
        height: "17.5261",
        fill: "white",
        transform: "translate(45 67)"
      })
    })]
  })]
});
// EXTERNAL MODULE: ../../node_modules/.pnpm/@wordpress+i18n@6.6.1/node_modules/@wordpress/i18n/build-module/index.js + 3 modules
var build_module = __webpack_require__("../../node_modules/.pnpm/@wordpress+i18n@6.6.1/node_modules/@wordpress/i18n/build-module/index.js");
// EXTERNAL MODULE: ../../node_modules/.pnpm/react@18.3.1/node_modules/react/index.js
var react = __webpack_require__("../../node_modules/.pnpm/react@18.3.1/node_modules/react/index.js");
;// ../../packages/js/onboarding/src/images/cards/visa.svg
const visa_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cmVjdCB3aWR0aD0iNjQiIGhlaWdodD0iNDAiIGZpbGw9IiNmZmYiIHJ4PSIzIi8+PHBhdGggZmlsbD0iIzFDMzRDMyIgZD0iTTI4LjY1NiAyNy4yNTVoLTMuODYxbDIuNDE1LTE0LjAwMWgzLjg2MXptMTMuOTk4LTEzLjY1OUExMC4xIDEwLjEgMCAwIDAgMzkuMTkgMTNjLTMuODEzIDAtNi40OTggMS45MDYtNi41MTUgNC42MzItLjAzMSAyLjAxIDEuOTIzIDMuMTI4IDMuMzg0IDMuNzk4IDEuNDk0LjY4NSAyLjAwMiAxLjEzMyAyLjAwMiAxLjc0My0uMDE1LjkzOC0xLjIwNyAxLjM3LTIuMzE5IDEuMzctMS41NDEgMC0yLjM2Ny0uMjIyLTMuNjIzLS43NDRsLS41MDgtLjIyNC0uNTQgMy4xNDNjLjkwNS4zODcgMi41NzQuNzMgNC4zMDYuNzQ1IDQuMDUyIDAgNi42OS0xLjg3NyA2LjcyLTQuNzgxLjAxNi0xLjU5NC0xLjAxNi0yLjgxNS0zLjI0LTMuODEzLTEuMzUxLS42NC0yLjE3OC0xLjA3My0yLjE3OC0xLjcyOC4wMTYtLjU5Ni43LTEuMjA2IDIuMjI0LTEuMjA2YTYuOSA2LjkgMCAwIDEgMi44NzYuNTM2bC4zNS4xNDh6Ii8+PHBhdGggZmlsbD0iIzFDMzRDMyIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNNDkuNTY3IDEzLjI1NGgyLjk4NmwzLjExNiAxNGgtMy41NzZzLS4zNS0xLjYwOC0uNDYtMi4xaC00Ljk1OGwtLjgxIDIuMWgtNC4wNTNsNS43MzYtMTIuODM5Yy4zOTgtLjkwOCAxLjA5Ny0xLjE2MSAyLjAxOC0xLjE2MW0tLjIzOSA1LjEyM3MtMS4yMjMgMy4xMTMtMS41NDEgMy45MThoMy4yMWMtLjE2LS43LS44OS00LjA1Mi0uODktNC4wNTJsLS4yNy0xLjIwNmMtLjExNC4zMS0uMjc4LjczOC0uMzkgMS4wMjYtLjA3NC4xOTUtLjEyNS4zMjYtLjExOS4zMTRNOC4wNjQgMTMuMjU0aDYuMjEyYy44NDIuMDMgMS41MjYuMjgzIDEuNzQ4IDEuMTc3bDEuMzUgNi40MzJ2LjAwMmwuNDE0IDEuOTM2IDMuNzgyLTkuNTQ3aDQuMDgzbC02LjA3IDEzLjk4NkgxNS41bC0zLjQ0Mi0xMi4xNjZDMTAuODcxIDE0LjQyNCA5LjUxNSAxMy45IDggMTMuNTM3eiIgY2xpcC1ydWxlPSJldmVub2RkIi8+PC9zdmc+";
;// ../../packages/js/onboarding/src/images/cards/mastercard.svg
const mastercard_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cGF0aCBmaWxsPSIjZmZmIiBkPSJNMCAwaDY0djQwSDB6Ii8+PGcgY2xpcC1wYXRoPSJ1cmwoI2EpIj48cGF0aCBmaWxsPSIjRkY1QTAwIiBkPSJNMzcuMzc2IDEwLjI4NEgyNi41NnYxOS40MzJoMTAuODE2eiIvPjxwYXRoIGZpbGw9IiNFQjAwMUIiIGQ9Ik0yNy4yOCAyMGMwLTMuOTQ4IDEuODU2LTcuNDUyIDQuNzA0LTkuNzE2QTEyLjMgMTIuMyAwIDAgMCAyNC4zNiA3LjY0QzE3LjUyOCA3LjY0IDEyIDEzLjE2OCAxMiAyMHM1LjUyOCAxMi4zNiAxMi4zNiAxMi4zNmMyLjg4NCAwIDUuNTI4LS45OTYgNy42MjQtMi42NDRBMTIuMzQgMTIuMzQgMCAwIDEgMjcuMjggMjAiLz48cGF0aCBmaWxsPSIjRjc5RTFCIiBkPSJNNTEuOTY4IDIwYzAgNi44MzItNS41MjggMTIuMzYtMTIuMzYgMTIuMzYtMi44ODQgMC01LjUyOC0uOTk2LTcuNjI0LTIuNjQ0QTEyLjMgMTIuMyAwIDAgMCAzNi42ODggMjBjMC0zLjk0OC0xLjg1Ni03LjQ1Mi00LjcwNC05LjcxNmExMi4yNyAxMi4yNyAwIDAgMSA3LjYyLTIuNjQ0YzYuODM2IDAgMTIuMzY0IDUuNTY0IDEyLjM2NCAxMi4zNiIvPjwvZz48ZGVmcz48Y2xpcFBhdGggaWQ9ImEiPjxwYXRoIGZpbGw9IiNmZmYiIGQ9Ik0xMiA3LjY0aDQwdjI0LjcySDEyeiIvPjwvY2xpcFBhdGg+PC9kZWZzPjwvc3ZnPg==";
;// ../../packages/js/onboarding/src/images/cards/amex.svg
const amex_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48ZyBjbGlwLXBhdGg9InVybCgjYSkiPjxyZWN0IHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0iI2ZmZiIgcng9IjMiLz48cGF0aCBmaWxsPSIjMDA2RkNGIiBkPSJtNTYuNTMzIDkuODEzIDEuMjgtMy40OEw2NCA2LjM4N1YuMDUzTDAgMHY0MGw2NCAuMDUzdi02LjMybC01Ljg1My0uMDUzLTIuMDQtMi4zODctMi4xMiAyLjM4N2gtMTUuNjhWMjAuOTczaC01LjE3NEwzOS42IDYuMzMzaDYuMjkzbDEuNTIgMy4zMnYtMy4zMmg3LjgxNHpNNTIuMTIgMTIuMTJsLS4wMTMtMS40LjUzMyAxLjQgMi42IDYuOTQ3aDIuNTg3bDIuNjEzLTYuOTQ3LjUwNy0xLjM4N3Y4LjMzNEw2NCAxOS4xMlY4LjQ1M0w1OS4xNDcgOC40bC0yLjA1NCA1LjQxMy0uNTQ2IDEuNDY3LS41Ni0xLjQ2N0w1My45MiA4LjRINDkuNHYxMC42NjdoMi43MnptLTUuODUzIDYuOTQ3SDQ5LjRMNDQuNzA3IDguNGgtMy42NGwtNC43MiAxMC42NjdoMy4wOTNsLjgyNy0yLjA1NGg1LjE3M3ptLTMuOTQ3LTcuMDU0LjUzMy0xLjMzMy41MzQgMS4zMzMgMS4xMDYgMi42OTRoLTMuMjh6bS0xLjgyNyA4Ljk3NHYxMC42MjZINDkuNHYtMi4zMDZoLTYuMTg3di0xLjg1NGg2LjA2N1YyNS4xNmgtNi4wNjd2LTEuODY3SDQ5LjR2LTIuMzA2em0xOC44MTQgMTAuNjI2aDMuNTMzbC00Ljk4Ny01LjMzMyA0Ljk4Ny01LjI5M2gtMy40OGwtMy4yMTMgMy40NTMtMy4yLTMuNDUzSDQ5LjRsNC45NzMgNS4zMzMtNC45NzMgNS4yOTNoMy40NGwzLjI0LTMuNDY2em0xLjM0Ni01LjM0Nkw2NCAyOS4zODd2LTYuMDk0eiIvPjwvZz48ZGVmcz48Y2xpcFBhdGggaWQ9ImEiPjxyZWN0IHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0iI2ZmZiIgcng9IjMiLz48L2NsaXBQYXRoPjwvZGVmcz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/cards/discover.svg
const discover_namespaceObject = __webpack_require__.p + "static/media/discover.60e3471c.svg";
;// ../../packages/js/onboarding/src/images/cards/applepay.svg
const applepay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cGF0aCBmaWxsPSIjZmZmIiBkPSJNMCAwaDY0djQwSDB6Ii8+PHBhdGggZmlsbD0iIzAwMCIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMTguOTIgMTMuMzJjLS41LjYtMS4zMiAxLjA5LTIuMTMgMS4wMi0uMS0uODIuMy0xLjcuNzYtMi4yNC41LS42MiAxLjQtMS4wNyAyLjEyLTEuMS4wOC44Ni0uMjUgMS43LS43NSAyLjMybS43NCAxLjE4YTQuNDUgNC40NSAwIDAgMC0xLjkuNDMgMi43IDIuNyAwIDAgMS0uODQuMjVjLS4yNSAwLS41NS0uMTItLjg5LS4yNi0uNDQtLjE3LS45NC0uMzgtMS40Ny0uMzdhMy40NyAzLjQ3IDAgMCAwLTIuOTYgMS44MmMtMS4yNyAyLjItLjMzIDUuNDguOSA3LjI4LjYuODkgMS4zMiAxLjg2IDIuMjcgMS44My40Mi0uMDIuNzItLjE0IDEuMDMtLjI4LjM2LS4xNS43My0uMzEgMS4zMS0uMzEuNTYgMCAuOTIuMTUgMS4yNi4zLjMyLjE1LjYzLjI4IDEuMS4yNy45OC0uMDEgMS42LS44OSAyLjItMS43OC42NS0uOTUuOTMtMS44OS45Ny0yLjAzdi0uMDFsLS4wMS0uMDJjLS4yMi0uMS0xLjg4LS44Ni0xLjktMi45MmEzLjI4IDMuMjggMCAwIDEgMS41My0yLjc0bC4wMy0uMDJhMy4zNCAzLjM0IDAgMCAwLTIuNjMtMS40NG02LjggMTAuODdWMTIuMDJoNC45NmE0LjE2IDQuMTYgMCAwIDEgNC4zNCA0LjM4YzAgMi42LTEuODIgNC40LTQuNDEgNC40SDI4LjV2NC41N2gtMi4wNXptMi4wNS0xMS42aDIuMzZjMS43OCAwIDIuOC45NiAyLjggMi42NCAwIDEuNjktMS4wMiAyLjY2LTIuOCAyLjY2SDI4LjV2LTUuM3ptMTQuMDIgMTBhMy4zOCAzLjM4IDAgMCAxLTMuMDMgMS43Yy0xLjkgMC0zLjIzLTEuMTUtMy4yMy0yLjg4IDAtMS43IDEuMjktMi43IDMuNjctMi44NGwyLjU1LS4xNXYtLjc0YzAtMS4wOS0uNy0xLjY4LTEuOTUtMS42OC0xLjA0IDAtMS43OS41NC0xLjk0IDEuMzZoLTEuODVjLjA2LTEuNzMgMS42Ny0yLjk4IDMuODUtMi45OCAyLjM0IDAgMy44NyAxLjI0IDMuODcgMy4xNnY2LjY1aC0xLjl2LTEuNnptLTIuNDguMTJjLTEuMDkgMC0xLjc4LS41My0xLjc4LTEuMzUgMC0uODQuNjctMS4zMiAxLjk1LTEuNGwyLjI3LS4xNXYuNzZjMCAxLjI1LTEuMDUgMi4xNC0yLjQ0IDIuMTRtMTAuNzEgMkM0OS45NCAyOC4yMyA0OSAyOSA0NyAyOWE2IDYgMCAwIDEtLjc4LS4wNXYtMS42bC42LjAzYy45IDAgMS40Mi0uMzggMS43My0xLjM5bC4xOS0uNTktMy40OC05LjcyaDIuMTVsMi40MSA3LjloLjA0bDIuNDItNy45aDIuMDh6IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/cards/googlepay.svg
const googlepay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cGF0aCBmaWxsPSIjZmZmIiBkPSJNMCAwaDY0djQwSDB6Ii8+PHBhdGggZmlsbD0iIzVGNjM2OCIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMzAuOSAyNS4wN3YtNS4yOGgyLjg2YTQuMiA0LjIgMCAwIDAgMi45Ni0xLjEgMy41NiAzLjU2IDAgMCAwIDEuMjQtMi43NyAzLjU4IDMuNTggMCAwIDAtMS4yNC0yLjc1IDQuMjIgNC4yMiAwIDAgMC0yLjk2LTEuMTNoLTQuNTh2MTMuMDN6bTAtNi44OHYtNC41NWgyLjljLjY1LS4wMSAxLjI3LjI0IDEuNzEuN2EyLjE5IDIuMTkgMCAwIDEgMCAzLjE4Yy0uNDUuNDUtMS4wNy43LTEuNzEuNjd6bTE0LjA3LTEuMzNjLS43NC0uNjctMS43NS0xLTMuMDMtMS0xLjY0IDAtMi44Ny41OS0zLjcxIDEuNzVsMS41Mi45M2EyLjY3IDIuNjcgMCAwIDEgMi4zLTEuMThjLjYtLjAxIDEuMi4yIDEuNjYuNi40NS4zNy43Mi45Mi43MSAxLjQ5di4zOGE1LjI0IDUuMjQgMCAwIDAtMi41My0uNTVjLTEuMiAwLTIuMTYuMjgtMi44OC44MmEyLjYyIDIuNjIgMCAwIDAtMS4wOCAyLjJjLS4wMi44NC4zNiAxLjY1IDEuMDIgMi4xOS42OC41OCAxLjUzLjg3IDIuNTQuODcgMS4yIDAgMi4xNC0uNSAyLjg2LTEuNTNoLjA3djEuMjRoMS42NnYtNS41YzAtMS4xNS0uMzctMi4wNS0xLjExLTIuNzFtLTQuNjkgNi41N2ExLjMyIDEuMzIgMCAwIDEtLjU3LTEuMDljMC0uNDguMjMtLjg5LjctMS4yMi40OC0uMzMgMS4wNi0uNSAxLjc2LS41Ljk3IDAgMS43Mi4yMSAyLjI2LjYzIDAgLjctLjI5IDEuMzItLjg2IDEuODRhMi44IDIuOCAwIDAgMS0xLjk1Ljc4Yy0uNDggMC0uOTYtLjE1LTEuMzQtLjQ0bTE1LjI4LTcuMjdMNDkuOCAyOWgtMS43OGwyLjE0LTQuNS0zLjgtOC4zNGgxLjg4bDIuNzUgNi40SDUxbDIuNjctNi40eiIgY2xpcC1ydWxlPSJldmVub2RkIi8+PHBhdGggZmlsbD0iIzQyODVGNCIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMjMuOTIgMTguNjZjMC0uNTEtLjA0LTEuMDItLjEzLTEuNTNIMTYuNXYyLjg5aDQuMThhMy40NiAzLjQ2IDAgMCAxLTEuNTUgMi4yN3YxLjg3aDIuNWE3LjIgNy4yIDAgMCAwIDIuMy01LjV6IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjMzRBODUzIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik0xNi41IDI1Ljk3YzIuMDkgMCAzLjg0LS42NiA1LjEyLTEuOGwtMi40OS0xLjg4Yy0uNjkuNDYtMS41OC43Mi0yLjYzLjcyYTQuNiA0LjYgMCAwIDEtNC4zMy0zLjFIOS42djEuOTRhNy43NiA3Ljc2IDAgMCAwIDYuOSA0LjEyIiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjRkJCQzA0IiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik0xMi4xNyAxOS45MmE0LjM1IDQuMzUgMCAwIDEgMC0yLjg3di0xLjkzSDkuNmE3LjI4IDcuMjggMCAwIDAgMCA2LjczeiIgY2xpcC1ydWxlPSJldmVub2RkIi8+PHBhdGggZmlsbD0iI0VBNDMzNSIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMTYuNSAxMy45NmMxLjEtLjAxIDIuMTcuMzkgMi45NyAxLjEzbDIuMi0yLjE0QTcuNTYgNy41NiAwIDAgMCAxNi41IDExYy0yLjkyIDAtNS41OSAxLjYtNi45IDQuMTJsMi41NyAxLjkzYTQuNiA0LjYgMCAwIDEgNC4zMy0zLjA5IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/cards/jcb.svg
const jcb_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMiIgaGVpZ2h0PSIxOCIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTYgLTIgMzQgMjIiPjxwYXRoIGZpbGw9IiNmZmYiIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTIxLjY2IDEzLjg2NWEzLjQgMy40IDAgMCAxLS45NzMgMi4zNzIgMy4zIDMuMyAwIDAgMS0yLjM0OC45ODNILjMxNFYzLjk1NmEzLjQgMy40IDAgMCAxIC45NzItMi4zNzNBMy4zMiAzLjMyIDAgMCAxIDMuNjMzLjZIMjEuNjZ6IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSJ1cmwoI2EpIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik0xNS43ODIgOS4yYy41MTUuMDEyIDEuMDMzLS4wMjIgMS41NDYuMDE5LjUyLjA5OC42NDQuODkzLjE4MyAxLjE1My0uMzE1LjE3LS42ODkuMDYzLTEuMDMuMDk0aC0uNjk5em0xLjg0My0xLjQzYy4xMTUuNDA4LS4yNzQuNzc1LS42NjMuNzE4aC0xLjE4Yy4wMDgtLjM4NS0uMDE2LS44MDIuMDEyLTEuMTY3LjQ3My4wMTQuOTUtLjAyNyAxLjQyLjAyMWEuNTYuNTYgMCAwIDEgLjQxMi40MjhtMi44NC02LjA1MWMuMDIxLjc3OS4wMDMgMS42LjAwOSAyLjM5NC0uMDAyIDMuMjMzLjAwMyA2LjQ2Ni0uMDAzIDkuNjk4LS4wMiAxLjIxLTEuMDgyIDIuMjY0LTIuMjczIDIuMjg4LTEuMTkyLjAwNC0yLjM4NCAwLTMuNTc1LjAwMnYtNC44ODdjMS4yOTgtLjAwNyAyLjU5OC4wMTQgMy44OTUtLjAxLjYwMy0uMDM5IDEuMjYyLS40NCAxLjI5LTEuMTEuMDctLjY3Mi0uNTU3LTEuMTM3LTEuMTUyLTEuMjEtLjIzLS4wMDctLjIyMi0uMDY4IDAtLjA5NS41NjgtLjEyNCAxLjAxNC0uNzE4Ljg0Ny0xLjMxMy0uMTQzLS42MjctLjgyOC0uODY5LTEuMzk3LS44NjctMS4xNi0uMDA4LTIuMzIyLS4wMDItMy40ODMtLjAwNC4wMDctLjkxMi0uMDE2LTEuODI2LjAxMi0yLjczNy4wOTItMS4xOSAxLjE4LTIuMTcgMi4zNTUtMi4xNXoiIGNsaXAtcnVsZT0iZXZlbm9kZCIvPjxwYXRoIGZpbGw9InVybCgjYikiIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTEuNTAxIDMuOTkyYy4wMy0xLjIxIDEuMDk3LTIuMjU0IDIuMjg2LTIuMjcxIDEuMTg3LS4wMDQgMi4zNzUtLjAwMSAzLjU2Mi0uMDAyLS4wMDMgNC4wNDcuMDA2IDguMDk0LS4wMDUgMTIuMTQtLjA0NiAxLjE5NS0xLjEwMSAyLjIyLTIuMjc3IDIuMjQtMS4xOS4wMDUtMi4zOC4wMDEtMy41Ny4wMDJWMTEuMDVjMS4xNTYuMjc1IDIuMzY4LjM5MyAzLjU0Ny4yMS43MDUtLjExNSAxLjQ3NS0uNDY0IDEuNzE0LTEuMjAzLjE3Ni0uNjMyLjA3Ny0xLjI5Ny4xMDMtMS45NDZWNi42MDVINC44MmMtLjAwOS45OTYuMDE5IDEuOTk0LS4wMTUgMi45OS0uMDU1LjYxLS42NTQgMS0xLjIyNS45NzktLjcwOC4wMDctMi4xMS0uNTE5LTIuMTEtLjUxOS0uMDA0LTEuODY2LjAyLTQuMjAzLjAzLTYuMDYzIiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSJ1cmwoI2MpIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik04LjExIDcuMjEzYy0uMTA3LjAyMy0uMDIyLS4zNy0uMDQ5LS41MTkuMDA3LS45NDItLjAxNS0xLjg4NC4wMTItMi44MjUuMDkyLTEuMTk1IDEuMTktMi4xNzggMi4zNjgtMi4xNWgzLjQ3Yy0uMDAyIDQuMDQ3LjAwNyA4LjA5My0uMDA0IDEyLjE0LS4wNDYgMS4xOTUtMS4xMDEgMi4yMi0yLjI3NyAyLjI0LTEuMTkuMDA1LTIuMzguMDAxLTMuNTcuMDAydi01LjUzNWMuODE0LjY3NCAxLjkxNy43OCAyLjkzLjc4Ljc2MyAwIDEuNTIxLS4xMTggMi4yNjItLjI5NnYtMS4wMTRjLS44MzUuNDIxLTEuODE3LjY4OC0yLjc0Mi40NDctLjY0Ni0uMTYzLTEuMTE1LS43OTQtMS4xMDQtMS40NjctLjA3NS0uNy4zMzEtMS40NCAxLjAxMi0xLjY0OC44NDYtLjI2OCAxLjc2Ny0uMDYzIDIuNTYuMjg1LjE3LjA5LjM0Mi4yMDEuMjc0LS4wODZWNi43N2MtMS4zMjUtLjMxOS0yLjczNi0uNDM2LTQuMDY4LS4wODlhMyAzIDAgMCAwLTEuMDc0LjUzMiIgY2xpcC1ydWxlPSJldmVub2RkIi8+PGRlZnM+PGxpbmVhckdyYWRpZW50IGlkPSJhIiB4MT0iMTQuNjIyIiB4Mj0iMjAuNDc0IiB5MT0iOC45MSIgeTI9IjguOTEiIGdyYWRpZW50VW5pdHM9InVzZXJTcGFjZU9uVXNlIj48c3RvcCBzdG9wLWNvbG9yPSIjMDA3QjQwIi8+PHN0b3Agb2Zmc2V0PSIxIiBzdG9wLWNvbG9yPSIjNTVCMzMwIi8+PC9saW5lYXJHcmFkaWVudD48bGluZWFyR3JhZGllbnQgaWQ9ImIiIHgxPSIxLjQ5OCIgeDI9IjcuMzQ5IiB5MT0iOC45MSIgeTI9IjguOTEiIGdyYWRpZW50VW5pdHM9InVzZXJTcGFjZU9uVXNlIj48c3RvcCBzdG9wLWNvbG9yPSIjMUQyOTcwIi8+PHN0b3Agb2Zmc2V0PSIxIiBzdG9wLWNvbG9yPSIjMDA2REJBIi8+PC9saW5lYXJHcmFkaWVudD48bGluZWFyR3JhZGllbnQgaWQ9ImMiIHgxPSI4LjA2MSIgeDI9IjEzLjkxMiIgeTE9IjguOTEiIHkyPSI4LjkxIiBncmFkaWVudFVuaXRzPSJ1c2VyU3BhY2VPblVzZSI+PHN0b3Agc3RvcC1jb2xvcj0iIzZFMkIyRiIvPjxzdG9wIG9mZnNldD0iMSIgc3RvcC1jb2xvcj0iI0UzMDEzOCIvPjwvbGluZWFyR3JhZGllbnQ+PC9kZWZzPjwvc3ZnPg==";
;// ../../packages/js/onboarding/src/images/cards/cb.svg
const cb_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIzOCIgaGVpZ2h0PSIyNCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDM4IDI0Ij48ZyBjbGlwLXBhdGg9InVybCgjYSkiPjxwYXRoIGZpbGw9IiNmZmYiIGQ9Ik0zMiA5LjIzNGEzIDMgMCAwIDAtLjIyNi0xLjEzMiAyLjcgMi43IDAgMCAwLS42NDctLjkzMiAyLjYgMi42IDAgMCAwLTEuMDMtLjYyNnEtLjU1Ny0uMTc3LTEuNTI4LS4xNzVoLTguNjR2NS43NDNoOC42NDdxLjk2MS4wMDIgMS41MjYtLjE3NWEyLjY2IDIuNjYgMCAwIDAgMS4wMzEtLjYyNmMuMjgzLS4yNjkuNDk2LS41ODEuNjQ3LS45MzJxLjIyLS41NzIuMjItMS4xNDVtMCA2LjUxM3EwLS41OC0uMjI2LTEuMTMzYTIuNyAyLjcgMCAwIDAtLjY0Ny0uOTMyIDIuNiAyLjYgMCAwIDAtMS4wMy0uNjI1cS0uNTU3LS4xODEtMS41MjgtLjE4MmgtOC42NHY1Ljc1Nmg4LjY0N3EuOTYxLS4wMDIgMS41MjYtLjE4MWEyLjY2IDIuNjYgMCAwIDAgMS4wMzEtLjYyNmMuMjgzLS4yNy40OTYtLjU4Mi42NDctLjkzOS4xNDUtLjM3NS4yMi0uNzUuMjItMS4xMzhtLTEyLjg1LTMuNjQxQzE4Ljk3NiA4LjM5NiAxNi4yOTkgNiAxMi4wODMgNiA3LjcyNyA2IDUgOC41NjUgNSAxMi41YzAgNC4wNiAyLjg0IDYuNSA3LjA4MiA2LjUgNC4yNDcgMCA2LjkwNS0yLjQwOSA3LjA2OS02LjEyNUgxMi4zdi0uNzYzaDYuODV6Ii8+PC9nPjxyZWN0IHdpZHRoPSIzNi43OTUiIGhlaWdodD0iMjIuNzk1IiB4PSIuNjAzIiB5PSIuNjAzIiBzdHJva2U9IiMwMDAiIHN0cm9rZS1vcGFjaXR5PSIuMDciIHN0cm9rZS13aWR0aD0iMS4yMDUiIHJ4PSIxLjgwOCIvPjxkZWZzPjxjbGlwUGF0aCBpZD0iYSI+PHJlY3Qgd2lkdGg9IjM4IiBoZWlnaHQ9IjI0IiBmaWxsPSIjZmZmIiByeD0iMi40MSIvPjwvY2xpcFBhdGg+PC9kZWZzPjwvc3ZnPg==";
;// ../../packages/js/onboarding/src/images/cards/unionpay.svg
const unionpay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI1MiIgaGVpZ2h0PSIzNSIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDUyIDM1Ij48cGF0aCBmaWxsPSIjMDE3OThBIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Im00NC4wNTUgNS4yNTctOS43Mi0uMDAyaC0uMDAybC0uMDIyLjAwMWMtMS4zMzYuMDQtMi45OTkgMS4wOTMtMy4zMDEgMi4zOTFMMjYuNDEzIDI3LjY0Yy0uMzAzIDEuMzEuNTIxIDIuMzc3IDEuODQ3IDIuMzk2aDEwLjIxYzEuMzA2LS4wNjMgMi41NzQtMS4xMDQgMi44NzItMi4zODdsNC41OTYtMTkuOTkzYy4zMDgtMS4zMjQtLjUzNi0yLjM5OS0xLjg4NC0yLjM5OSIgY2xpcC1ydWxlPSJldmVub2RkIi8+PHBhdGggZmlsbD0iIzAyNDM4MSIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMjYuNDEzIDI3LjY0IDMxLjAxIDcuNjQ3Yy4zMDMtMS4yOTggMS45NjUtMi4zNSAzLjMtMi4zOWwtMy44NjQtLjAwMy02Ljk2Mi0uMDAyYy0xLjMzOS4wMjctMy4wMjQgMS4wODctMy4zMjYgMi4zOTVMMTUuNTYgMjcuNjRjLS4zMDQgMS4zMS41MjEgMi4zNzcgMS44NDYgMi4zOTZIMjguMjZjLTEuMzI2LS4wMi0yLjE1LTEuMDg2LTEuODQ3LTIuMzk2IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjREQwMjI4IiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Im0xNS41NiAyNy42NCA0LjU5OC0xOS45OTNjLjMwMy0xLjMwOCAxLjk4Ny0yLjM2OCAzLjMyNi0yLjM5NWwtOC45Mi0uMDAyYy0xLjM0NSAwLTMuMDcyIDEuMDcyLTMuMzggMi4zOTdMNi41ODggMjcuNjRhMi41IDIuNSAwIDAgMC0uMDUzLjM1OXYuMzdjLjA5Ljk1Ni44MzIgMS42NTEgMS44OTkgMS42NjdoOC45NzNjLTEuMzI1LS4wMi0yLjE1LTEuMDg2LTEuODQ2LTIuMzk2IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjZmZmIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik0yMy42NzIgMTkuODJoLjE2OHEuMjM0IDAgLjMwOS0uMTUybC40MzgtLjY0NWgxLjE3NWwtLjI0NS40MjRoMS40MDhsLS4xNzguNjVIMjUuMDdxLS4yODguNDI5LS43MTYuNDA0aC0uODczem0tLjE5My45MzNoMy4wODVsLS4xOTYuNzA2aC0xLjI0MWwtLjE5LjY4MmgxLjIwOGwtLjE5Ny43MDZoLTEuMjA3bC0uMjggMS4wMDhxLS4xMDUuMjUyLjI3Mi4yMjdoLjk4NGwtLjE4Mi42NTZoLTEuODlxLS41MzYgMC0uMzY5LS42MDVsLjM2LTEuMjg2aC0uNzczbC4xOTYtLjcwNmguNzcybC4xOS0uNjgyaC0uNzM4em00LjkyNS0xLjczNS0uMDQ5LjQxM3MuNTgyLS40MjkgMS4xMS0uNDI5aDEuOTU0bC0uNzQ3IDIuNjU4cS0uMDkzLjQ1NS0uNzk3LjQ1NWgtMi4yMTRsLS41MTggMS44NjdxLS4wNDQuMTUuMTI0LjE1MWguNDM1bC0uMTYuNThoLTEuMTA3cS0uNjM3IDAtLjUzMi0uMzc5bDEuNDY1LTUuMzE2em0xLjY1NC43NTFoLTEuNzQ0bC0uMjA4LjcxOHMuMjktLjIwNi43NzUtLjIxNGMuNDg0LS4wMDcgMS4wMzYgMCAxLjAzNiAwem0tLjYzMiAxLjY2NHEuMTk1LjAyNi4yMS0uMTUxbC4xMDctLjM3OGgtMS43NDdsLS4xNDYuNTN6bS0xLjE3OC44NmgxLjAwN2wtLjAxOS40MjdoLjI2OHEuMjAyIDAgLjIwMi0uMTI3bC4wOC0uMjc2aC44MzZsLS4xMTEuNDAzcS0uMTQyLjUwNS0uNzUyLjUzaC0uNTM3bC0uMDAyLjczMnEtLjAxNC4xNzYuMzIuMTc3aC41MDRsLS4xNjMuNThoLTEuMjA4cS0uNTA4LjAyMy0uNTAyLS40OHptLTEyLjE5NS02LjgxN3EtLjIwNy45ODUtLjk0NCAxLjUyMi0uNzMuNTI5LTEuODgyLjUyOS0xLjA4NCAwLTEuNTktLjU0My0uMzUyLS4zODYtLjM1Mi0uOTggMC0uMjQ1LjA2LS41MjhsLjgxOC0zLjg3OUgxMy40bC0uODA3IDMuODM1YTEuMiAxLjIgMCAwIDAtLjAzNC4yOTQuNzQuNzQgMCAwIDAgLjE1LjQ4M3EuMjE4LjI4LjcxNC4yOC41NzEgMCAuOTM3LS4yNzYuMzY1LS4yNzQuNDczLS43OGwuODEtMy44MzZoMS4yM3ptNS4xOTEtMS41MjZoLjk2OGwtLjc1OSAzLjQ2MmgtLjk2NnptLjMwNC0xLjI2MWguOTc3bC0uMTgzLjg0aC0uOTc2em0xLjUyMSA0LjQ2cS0uMzgtLjM1Ni0uMzgzLS45NjYgMC0uMTA2LjAxNC0uMjM2LjAxNC0uMTMzLjAzOC0uMjUyLjE3Mi0uODQ1LjczNi0xLjMzOWEyIDIgMCAwIDEgMS4zNi0uNDk2cS42NTQgMCAxLjAzMy4zNTkuMzguMzU5LjM4Ljk3NyAwIC4xMDYtLjAxNi4yNGE0IDQgMCAwIDEtLjA0LjI1OWMtLjExMi41NTMtLjM1Ni45OTUtLjczMyAxLjMxOHEtLjU2NS40ODgtMS4zNTYuNDg4LS42NTUgMC0xLjAzMy0uMzUybTEuODQ1LS42ODZxLjI1NS0uMjczLjM2Ny0uODI1YTIgMiAwIDAgMCAuMDM2LS4zNHEwLS4zMi0uMTY2LS40OTYtLjE2Ni0uMTc4LS40Ny0uMTc3YS44NS44NSAwIDAgMC0uNjU4LjI3OHEtLjI1OC4yNzgtLjM3Mi44NC0uMDE2LjA4NS0uMDI3LjE3YTEgMSAwIDAgMC0uMDA3LjE2cTAgLjMxNy4xNjYuNDkxLjE2NS4xNzQuNDcyLjE3NC40MDQgMCAuNjU5LS4yNzVtNy42MTIgMy4zODcuMjM0LS44MDhoMS4xOGwtLjA1MS4yOTZzLjYwMy0uMjk2IDEuMDM3LS4yOTZoMS40NmwtLjIzMy44MDhoLS4yM2wtMS4xIDMuODA4aC4yM2wtLjIxOS43NTdoLS4yM2wtLjA5NS4zMjhoLTEuMTQzbC4wOTYtLjMyOGgtMi4yNTVsLjIyLS43NTdoLjIyNmwxLjEwMS0zLjgwOHptMS4yNzMgMC0uMyAxLjAzcy41MTQtLjE5My45NTctLjI0OGMuMDk4LS4zNi4yMjUtLjc4Mi4yMjUtLjc4MnptLS40NCAxLjUxNC0uMyAxLjA4cy41NjktLjI3Ni45Ni0uM2EyNSAyNSAwIDAgMSAuMjI2LS43OHptLjIyMiAyLjI5NC4yMjYtLjc4M2gtLjg4MWwtLjIyNy43ODN6bTIuODU0LTQuNjY2aDEuMTFsLjA0Ny40MDNxLS4wMTIuMTUyLjE4Ni4xNTFoLjE5NmwtLjE5OC42ODJoLS44MTZxLS40NjUuMDI1LS40ODYtLjM1NHptLS4zMjUgMS40NjNoMy41OTRsLS4yMTEuNzMyaC0xLjE0NGwtLjE5Ni42OGgxLjE0M2wtLjIxMi43MzFIMzcuODFsLS4yODguNDI4aC42MjRsLjE0My44NThxLjAyOC4xMjcuMjI2LjEyN2guMTk0bC0uMjA0LjcwNmgtLjY4NXEtLjUzMS4wMjYtLjU1My0uMzUybC0uMTY1LS43ODQtLjU2Ny44MzRhLjYyLjYyIDAgMCAxLS42MTguMzI4SDM0Ljg3bC4yMDQtLjcwN2guMzI2Yy4xMzUgMCAuMjQ2LS4wNTguMzQ2LS4xNzdsLjg4OC0xLjI2SDM1LjQ5bC4yMTItLjczMmgxLjI0bC4xOTgtLjY4aC0xLjI0MnpNMTcuMTkyIDEzLjk1aC44NzJsLS4xLjUuMTI2LS4xNDNhMS4zNyAxLjM3IDAgMCAxIDEuMDMyLS40NDZxLjU1MSAwIC43OTkuMzE2LjI0Ny4zMTYuMTMuODc3bC0uNDggMi4zNmgtLjg5N2wuNDM0LTIuMTM5cS4wNjctLjMzMS0uMDM3LS40OTEtLjEwMy0uMTYtLjM4Ni0uMTU5LS4zNDYgMC0uNTgzLjIxMWExLjA0IDEuMDQgMCAwIDAtLjMxNi41ODhsLS40IDEuOTloLS44OTl6bTEwLjAxIDBoLjg3NGwtLjEuNS4xMjUtLjE0M2ExLjM3IDEuMzcgMCAwIDEgMS4wMzItLjQ0NnEuNTUgMCAuNzk4LjMxNmMuMTYzLjIxMS4yMS41MDMuMTMuODc3bC0uNDc5IDIuMzZoLS44OThsLjQzNC0yLjEzOXEuMDY4LS4zMzEtLjAzNi0uNDkxdC0uMzg2LS4xNTlxLS4zNDQgMC0uNTg0LjIxMWExLjAzIDEuMDMgMCAwIDAtLjMxNC41ODhsLS40MDIgMS45OWgtLjg5OHptNC4zMTktMi4xNDhoMi41MzdxLjczMiAwIDEuMTI0LjMyMi4zODcuMzI0LjM4Ny45M3YuMDEycTAgLjExNS0uMDEyLjI1N2E0IDQgMCAwIDEtLjA1LjI4NCAyLjE4NiAyLjE4NiAwIDAgMS0yLjE5OSAxLjc3OGgtMS4zNmwtLjQyIDIuMDI4SDMwLjM1em0uNjM0IDIuNjA3aDEuMTI4cS40NDMtLjAwMS42OTgtLjJjLjE2OS0uMTM1LjI4LS4zNC4zNDItLjYxOGwuMDI0LS4xNHEuMDA4LS4wNi4wMDktLjEyIDAtLjI5Ny0uMjE2LS40MzMtLjIxNS0uMTM2LS42ODMtLjEzNUgzMi41em04LjY4NSAzLjY3NGMtLjM3Mi43NzktLjcyNyAxLjIzMi0uOTM1IDEuNDQzLS4yMDkuMjA5LS42MjIuNjk1LTEuNjE3LjY1OGwuMDg2LS41OTRjLjgzNy0uMjU0IDEuMjktMS4zOTcgMS41NDgtMS45MDNsLS4zMDctMy43MjguNjQ3LS4wMDloLjU0NGwuMDU4IDIuMzM5IDEuMDE5LTIuMzM5aDEuMDMxem0tMi44ODQtMy44NTEtLjQxLjI3N2MtLjQyOC0uMzMtLjgxOS0uNTMzLTEuNTczLS4xOS0xLjAyOC40Ny0xLjg4NiA0LjA2Mi45NDMgMi44NzlsLjE2MS4xODggMS4xMTQuMDI3LjczLTMuMjY0em0tLjYzMyAxLjc4NWMtLjE3OC41MTgtLjU3OC44NjEtLjg5Ljc2NHMtLjQyNS0uNTk2LS4yNDQtMS4xMTVjLjE3OS0uNTIuNTgtLjg2Mi44OTEtLjc2NC4zMTMuMDk1LjQyNi41OTUuMjQzIDEuMTE1IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjRTAyRjQxIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Im0zNC4zMzMgNS4yNjEtMy44ODctLjAwOCAzLjg2NS4wMTdjLjAwNyAwIC4wMTQtLjAwOS4wMjItLjAwOSIgY2xpcC1ydWxlPSJldmVub2RkIi8+PHBhdGggZmlsbD0iIzJFNEY3RCIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJtMzAuNDQ3IDUuMjc0LTYuOTEtLjAyNGEuMTQuMTQgMCAwIDAtLjA1My4wMTV6IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/cards/diners.svg
const diners_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIxOCIgaGVpZ2h0PSIxNiIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTIgLTIgMjIgMjAiPjxwYXRoIGZpbGw9IiMyNTREOTgiIGQ9Ik0xMi4zOCA3Ljk4NmMtLjAwNC0xLjk3OC0xLjIwNi0zLjY2NS0yLjktNC4zMzN2OC42NjZjMS42OTQtLjY3IDIuODk2LTIuMzU0IDIuOS00LjMzM20tNi4xMzIgNC4zM1YzLjY1NWMtMS42OTMuNjctMi44OTMgMi4zNTUtMi44OTcgNC4zMzIuMDA0IDEuOTc3IDEuMjA0IDMuNjYyIDIuODk3IDQuMzNNNy44NjUuNjYzQzMuOTMuNjYzLjc0NSAzLjk0Ljc0NCA3Ljk4NmMwIDQuMDQ0IDMuMTg3IDcuMzIyIDcuMTIgNy4zMjJzNy4xMjItMy4yNzggNy4xMjMtNy4zMjJjMC00LjA0NS0zLjE4OS03LjMyMy03LjEyMi03LjMyNE03Ljg0NyAxNkMzLjU0MyAxNi4wMiAwIDEyLjQzNSAwIDguMDcgMCAzLjI5OCAzLjU0MyAwIDcuODQ3IDBoMi4wMThDMTQuMTE4IDAgMTggMy4yOTcgMTggOC4wNyAxOCAxMi40MzIgMTQuMTE4IDE2IDkuODY1IDE2eiIvPjwvc3ZnPg==";
;// ../../packages/js/onboarding/src/images/cards/eftpos.svg
const eftpos_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIzMyIgaGVpZ2h0PSIxMSIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTIgMCAzNyAxMSI+PHBhdGggZmlsbD0idXJsKCNhKSIgZD0iTTYuMTA0IDEuNzU4Yy0xLjUxOC42OTMtMi41NDUgMi4wMjEtMi41NDUgMy41NDUgMCAxLjkyMyAxLjc3MiAzLjQ4MyAzLjk1NyAzLjQ4MyAxLjAwMyAwIDEuNzA4LS4yMzIgMi41MzMtLjcyOC4wODgtLjA1My4xODYtLjA5Mi4yNS0uMDEuMDM4LjA0Ny4wMjMuMTA0LS4wMDYuMTU2LS45IDEuNjUzLTIuNzMzIDIuODAxLTQuNzkgMi44MDFhNS41MDMgNS41MDMgMCAwIDEtMy40NDQtOS43OTRjLjk0My0uNzU3IDMuMzA2LS44NjIgNC4wNDUuNTQ3Ii8+PHBhdGggZmlsbD0iI0U1MDA1NiIgZD0iTTEwLjIzIDMuODg5YzAgMS44MjgtMS43NDYgMy4zMS0zLjkgMy4zMS0uMzEzIDAtMS4xNjEtLjA0My0xLjc2OS0uMzI2LS4xNzItLjA4LS4xNTUtLjE4Mi0uMDM2LS4yMy4yNzYtLjExNSAyLjQ0LS41MyAyLjQ0LTIuNzU0UzQuNjY5LjAzOSAyLjA1OSAxLjIxMUE1LjQ4IDUuNDggMCAwIDEgNS41MDMuMDAxYzIuNTU1IDAgNC43MjYgMS43NCA0LjcyNiAzLjg4OCIvPjxwYXRoIGZpbGw9IiNmZmYiIGQ9Ik0xNC4xNDcgNC4wMTdjLTEuMTg2IDAtMS44Mi43MTMtMS44MiAxLjYzNnYuMDI3YzAgLjkyOC41MDMgMS41MzcgMS43NjcgMS41MzcuOTEzIDAgMS41MjctLjI5NCAxLjc4OS0uOTg2aC0uODgxYy0uMTMyLjIyNS0uMzc4LjM1MS0uODUuMzUxLS42NDUgMC0uOTY2LS4yMzYtMS4wNS0uNjY2aDIuODIzdi0uMzJjMC0uOTEzLS42MTQtMS41OC0xLjc3OS0xLjU4bS0xLjAzNCAxLjNjLjEwNC0uNDI1LjQ1LS42NzEgMS4wNDktLjY3MS41ODIgMCAuODgxLjIxNS45Ni42NzF6bTYuMzc1LTIuMDIzaC0uNjgyYzAgLjEzNi0uMDA1LjM1Ni0uMDMyLjQ5OC0uMDQ3LjI1Mi0uMTEuMzA1LS4zMzUuMzI2LS4xNDIuMDEtLjMuMDEtLjQ1MS4wMWgtLjUzNXYtLjEyNmMwLS40NTYuMDg5LS41NC40ODgtLjU0aC4yNjR2LS42NWgtLjM1NGMtLjg3IDAtMS4xNy4yOTMtMS4xNyAxLjE1OXYuMTU4aC0uNzA4di42OGguNzA4djIuMzJoLjc2NmwuMDA1LTIuMzJoMS4yN3YuOTQ1YzAgMS4wMjMuMjczIDEuMzc1IDEuMjc0IDEuMzc1aC41NzJ2LS43MmgtLjM2MmMtLjYxOSAwLS43MTgtLjA4OS0uNzE4LS43ODZ2LS44MTNoMS4wOHYtLjY4MmgtMS4wOHptMy40NzguNzM0Yy0uNTg3IDAtMS4wMzguMjQyLTEuMjcuNjU2bC0uMDY2LS41NTZoLS42ODl2NC4wNjZoLjc5MlY2LjY1Yy4yMTUuMzU3LjYxLjU1NiAxLjIxMi41NTYuODUgMCAxLjU1My0uNTE0IDEuNTUzLTEuNTQ4di0uMDI2YzAtMS4wNDQtLjU4Ny0xLjYwNS0xLjUzMi0xLjYwNW0uNzA5IDEuNjI2YzAgLjU3Mi0uMy44ODctLjk4MS44ODctLjY0NSAwLS45NzYtLjMyLS45NzYtLjg5MnYtLjAyYzAtLjU5NC4zNzMtLjk0NS45ODYtLjk0NS42NDYgMCAuOTcuMzI1Ljk3Ljk1em0yLjkzOC0xLjYzNmMtMS4wNzYgMC0xLjgwNS42MDMtMS44MDUgMS42MXYuMDMyYzAgLjk4LjU0IDEuNTU4IDEuNzg5IDEuNTU4IDEuMjEyIDAgMS44MjYtLjYwMyAxLjgyNi0xLjU1OHYtLjAzMmMwLTEuMDE4LS43MTQtMS42MS0xLjgxLTEuNjFtLjk4NiAxLjYzNmMwIC41NzItLjI5OS44ODctLjk4Ni44ODctLjY2MSAwLS45ODEtLjMxLS45ODEtLjg4N3YtLjAyNmMwLS42Mi4zNTYtLjk0NS45OTEtLjk0NS42NSAwIC45NzYuMzM2Ljk3Ni45NDV6bTIuOTEyLS4zNjJjLS43ODItLjA1Mi0uOTk3LS4xMDQtLjk5Ny0uMzI1IDAtLjE4My4xNTItLjM0LjcxMy0uMzQuNDkzIDAgLjc5OC4xMTUuODY2LjQxNGguODZjLS4xNjMtLjY3Ny0uNjk3LTEuMDIzLTEuNzE1LTEuMDIzcy0xLjUxMS40My0xLjUxMSAxLjAxMmMwIC42MjUuNTI0LjgyNCAxLjQ1OC44NzcuNzc3LjA0MiAxLjAxOC4wODkgMS4wMTguMzE0IDAgLjIyLS4xODkuMzU3LS43NTUuMzU3LS41ODMgMC0uODQ1LS4xMjYtLjkyOS0uNDQ2aC0uOTEzYy4xMzEuNzI0LjY5OCAxLjA4NiAxLjgxIDEuMDg2IDEuMDU0IDAgMS41ODQtLjQzIDEuNTg0LTEuMDI4IDAtLjY0Ni0uNDUtLjgzNS0xLjQ5LS44OThtMS44My0uNjE1YS4zNS4zNSAwIDAgMS0uMjM3LS4wODJxLS4wOTQtLjA4Mi0uMDk0LS4yNFY0LjM0YS40LjQgMCAwIDEgLjA0My0uMTc0LjMuMyAwIDAgMSAuMTE3LS4xMTUuMzQuMzQgMCAwIDEgLjE2Ny0uMDRxLjA0NyAwIC4wODkuMDFhLjMuMyAwIDAgMSAuMTk4LjE0MnEuMDQ1LjA3Mi4wNDUuMTc2di4wMTdhLjQuNCAwIDAgMS0uMDExLjA5Ni4zLjMgMCAwIDEtLjAzNC4wNzguMy4zIDAgMCAxLS4xMTcuMTEuNC40IDAgMCAxLS4xNjYuMDM3bTAtLjA1NWEuMjcuMjcgMCAwIDAgLjE5Mi0uMDdxLjA3NS0uMDY4LjA3NS0uMnYtLjAxYS4yNy4yNyAwIDAgMC0uMDc2LS4yMDMuMjcuMjcgMCAwIDAtLjE5NC0uMDcyLjI2LjI2IDAgMCAwLS4xOTIuMDc1LjI3LjI3IDAgMCAwLS4wNzYuMjAydi4wMDhxMCAuMTMuMDc2LjJ0LjE5NS4wN20uMDA0LS4yMzloLS4wNzF2LjEyN2gtLjA1OXYtLjM0aC4xMzZxLjA3MiAwIC4xMDEuMDI3dC4wMy4wNzNhLjEuMSAwIDAgMS0uMDE3LjA1Ny4xLjEgMCAwIDEtLjA1MS4wM3EuMDMyLjAwNy4wNDYuMDI3YS4xLjEgMCAwIDEgLjAxNC4wNTh2LjA1cTAgLjAwNi4wMDIuMDFsLjAwNC4wMDdoLS4wNmwtLjAwMy0uMDA2LS4wMDEtLjAxMXYtLjA1cTAtLjAzMy0uMDEyLS4wNDZ0LS4wNi0uMDEzbTAtLjA1cS4wNDQuMDAyLjA2My0uMDE1LjAxNy0uMDE1LjAxOC0uMDQ3IDAtLjAyNi0uMDItLjAzOWEuMS4xIDAgMCAwLS4wNTgtLjAxM2gtLjA3NHYuMTE0eiIvPjxkZWZzPjxsaW5lYXJHcmFkaWVudCBpZD0iYSIgeDE9IjUuMjA5IiB4Mj0iMy4xMDMiIHkxPSI3LjMxNiIgeTI9Ii0zLjUxNiIgZ3JhZGllbnRVbml0cz0idXNlclNwYWNlT25Vc2UiPjxzdG9wIG9mZnNldD0iLjE0MSIgc3RvcC1jb2xvcj0iI0U1MDA1NiIvPjxzdG9wIG9mZnNldD0iLjc1IiBzdG9wLWNvbG9yPSIjMUYwMDM4Ii8+PC9saW5lYXJHcmFkaWVudD48L2RlZnM+PC9zdmc+";
;// ../../packages/js/onboarding/src/images/payment-methods/woopay.svg
const woopay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIzOSIgaGVpZ2h0PSIyNCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDM5IDI0Ij48cmVjdCB3aWR0aD0iMzgiIGhlaWdodD0iMjQiIHg9Ii44IiBmaWxsPSIjODczRUZGIiByeD0iMiIvPjxyZWN0IHdpZHRoPSIzNyIgaGVpZ2h0PSIyMyIgeD0iMS4zIiB5PSIuNSIgc3Ryb2tlPSIjMDAwIiBzdHJva2Utb3BhY2l0eT0iLjA3IiByeD0iMS41Ii8+PHBhdGggZmlsbD0iI2ZmZiIgZD0iTTI5LjMzIDE2LjA1NWEuNi42IDAgMCAwIC4xNzkuMDU3cS4xMTIuMDIuMjI2LjAyYS43LjcgMCAwIDAgLjM3OC0uMDk1LjYuNiAwIDAgMCAuMjQ1LS4zMDJsLjMyMi0uNzQ2LjA3NS42MzItMi4wNC01LjAzM2gxLjA0OWwxLjM0IDMuNDM3IDEuMzQxLTMuNDM3aDEuMDQ4bC0yLjIxIDUuNDFxMCAuMDEtLjAwOS4wMXYuMDJxLS4xNS4zNDgtLjM3Ny41NjZhMS4zIDEuMyAwIDAgMS0uNS4zMTFxLS4yNzUuMDk1LS42MjQuMDk1YTIuNyAyLjcgMCAwIDEtLjU5NS0uMDY2em0tMy41MDUtLjc5MnEtLjU4NSAwLTEuMDQ5LS4yODRhMiAyIDAgMCAxLS43MjctLjgzcS0uMjU1LS41NC0uMjU1LTEuMjc1IDAtLjcyNy4yNTUtMS4yNjYuMjY1LS41NDcuNzI3LS44NGExLjkgMS45IDAgMCAxIDEuMDQ5LS4yOTNxLjQ3MSAwIC44ODcuMjM2LjQxNi4yMjYuNjguNjQybC0uMDI4LjcyN3EtLjE0My0uMjkzLS41MS0uNTFhMS40NSAxLjQ1IDAgMCAwLS43NDYtLjIxN3EtLjM4NyAwLS42OS4xOTlhMS4yNCAxLjI0IDAgMCAwLS40NTMuNTM4cS0uMTUuMzQtLjE1Ljc4NCAwIC42OC4zNDggMS4xMDQuMzUuNDE2Ljk0NS40MTYuMzg2IDAgLjc0Ni0uMjA4LjM2Ny0uMjA3LjUxLS41MWwuMDE4LjcyN3EtLjI2NC4zOTctLjY3LjYzM2ExLjggMS44IDAgMCAxLS44ODcuMjI3bTEuNDczLS4xMTR2LTQuNTZoLjk3MnY0LjU2em0tOC41NS4wMDF2LTYuM2gyLjc1N3EuNjQyIDAgMS4xMDUuMjY0LjQ2Mi4yNjUuNzA4LjcxOHQuMjQ2Ljk5Mi0uMjQ2Ljk5MWExLjggMS44IDAgMCAxLS43MTguNzA4cS0uNDYyLjI2NS0xLjA5NS4yNjVoLTEuODEzdi0uOTU0aDEuNjYycS4zMjEgMCAuNTY3LS4xMjNhLjk1Ljk1IDAgMCAwIC4zNzctLjM1OXEuMTQyLS4yMzYuMTQyLS41MjhhMSAxIDAgMCAwLS4xNDItLjUzLjg3Ljg3IDAgMCAwLS4zNzctLjM1OCAxLjI1IDEuMjUgMCAwIDAtLjU2Ny0uMTIzaC0xLjUxdjUuMzM1em0tOS44MzIuMTA4Yy43MzMgMCAxLjMyMi0uMzYyIDEuNzY2LTEuMTk1bC45ODctMS44NDh2MS41NjdjMCAuOTI0LjU5OCAxLjQ3NiAxLjUyMiAxLjQ3Ni43MjQgMCAxLjI1OS0uMzE3IDEuNzc1LTEuMTk1bDIuMjc0LTMuODRjLjQ5OC0uODQzLjE0NS0xLjQ3Ny0uOTUxLTEuNDc3LS41OSAwLS45Ny4xOS0xLjMxNC44MzNsLTEuNTY3IDIuOTQ0VjkuOTA1YzAtLjc3OS0uMzcxLTEuMTYtMS4wNi0xLjE2LS41NDMgMC0uOTc4LjIzNi0xLjMxMy44ODlMOS41NiAxMi41MjN2LTIuNTljMC0uODM0LS4zNDUtMS4xODctMS4xNzgtMS4xODdINi42NzhjLS42NDMgMC0uOTY5LjI5OS0uOTY5Ljg1MSAwIC41NTMuMzQ0Ljg3Ljk3Ljg3aC42OTd2My4zMDZjMCAuOTMzLjYyNSAxLjQ4NSAxLjU0IDEuNDg1Ii8+PC9zdmc+";
;// ../../packages/js/onboarding/src/images/payment-methods/afterpay.svg
const afterpay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZGF0YS1uYW1lPSJMYXllciAxIiB2aWV3Qm94PSIwIDAgMzggMjQiPjxwYXRoIGZpbGw9IiNCMkZDRTQiIGQ9Ik0zNSAwSDNhMyAzIDAgMCAwLTMgM3YxOGEzIDMgMCAwIDAgMyAzaDMyYTMgMyAwIDAgMCAzLTNWM2EzIDMgMCAwIDAtMy0zIi8+PHBhdGggZD0ibTM2LjEyIDEwLTEuMDYtLjYxTDM0IDguNzVhMS4wNyAxLjA3IDAgMCAwLTEuNi45M3YuMTNhLjIzLjIzIDAgMCAwIC4xLjE5bC41LjI4YS4yLjIgMCAwIDAgLjI4LS4wOC4yLjIgMCAwIDAgMC0uMXYtLjMyYS4yMS4yMSAwIDAgMSAuMi0uMjJoLjEybDEgLjU3IDEgLjU2YS4yMi4yMiAwIDAgMSAuMDcuM2wtLjA3LjA3LTEgLjU2LTEgLjU3YS4yMS4yMSAwIDAgMS0uMjktLjA3LjI0LjI0IDAgMCAxIDAtLjEydi0uMTZhMS4wNyAxLjA3IDAgMCAwLTEuNi0uOTNsLTEuMDguNjItMS4wNi42MWExLjA4IDEuMDggMCAwIDAtLjQgMS40NiAxIDEgMCAwIDAgLjQuNGwxLjA2LjYxIDEuMDguNjFhMS4wNyAxLjA3IDAgMCAwIDEuNi0uOTN2LS4xM2EuMjMuMjMgMCAwIDAtLjEtLjE5bC0uNS0uMjlhLjIuMiAwIDAgMC0uMjguMDguMjMuMjMgMCAwIDAgMCAuMTF2LjMyYS4yMS4yMSAwIDAgMS0uMi4yMi4zLjMgMCAwIDEtLjEyIDBsLTEtLjU3LTEtLjU2QS4yMi4yMiAwIDAgMSAzMCAxM2wuMDctLjA3IDEtLjU2IDEtLjU3YS4yMS4yMSAwIDAgMSAuMjkuMDcuMjQuMjQgMCAwIDEgMCAuMTJ2LjE2YTEuMDcgMS4wNyAwIDAgMCAxLjYuOTNsMS4wOC0uNjIgMS4wNi0uNjFhMS4wNiAxLjA2IDAgMCAwIC4zNC0xLjQ3IDEgMSAwIDAgMC0uMzItLjM4bS02Ljk4LjE4LTIuNDkgNS4xNGgtMWwuOTMtMS45Mi0xLjQ2LTMuMjJoMS4wNmwuOTQgMi4xNSAxLTIuMTVaTTQuMjUgMTJhMSAxIDAgMSAwLTEgMS4wNSAxIDEgMCAwIDAgMS0xem0wIDEuODN2LS40OGExLjQ5IDEuNDkgMCAwIDEtMS4xNi41NCAxLjc5IDEuNzkgMCAwIDEtMS43NS0xLjgzVjEyYTEuODIgMS44MiAwIDAgMSAxLjc1LTEuODkgMS40NyAxLjQ3IDAgMCAxIDEuMTQuNTN2LS40NmguODl2My42NVpNOS41MiAxM2MtLjMyIDAtLjQtLjEyLS40LS40MlYxMWguNTd2LS43OWgtLjU3di0uOTJIOC4ydi44OUg3di0uMzdjMC0uMy4xMi0uNDIuNDQtLjQyaC4ydi0uNzFoLS40M2MtLjc2IDAtMS4xMi4yNS0xLjEyIDF2LjQ5aC0uNTFWMTFoLjUxdjIuODZIN1YxMWgxLjJ2MS43OWMwIC43NS4yOCAxLjA3IDEgMS4wN2guNVYxM1ptMy4zLTEuMzNhLjg3Ljg3IDAgMCAwLS45MS0uNzUuODkuODkgMCAwIDAtLjkyLjc1Wm0tMS44Mi41N2EuOTEuOTEgMCAwIDAgLjk0Ljg1IDEgMSAwIDAgMCAuODYtLjQ3aC45NGExLjc5IDEuNzkgMCAwIDEtMS44MiAxLjI3QTEuOCAxLjggMCAwIDEgMTAgMTIuMjJWMTJhMS44OSAxLjg5IDAgMSAxIDMuNzggMCAxIDEgMCAwIDEgMCAuMjNabTguNjYtLjI0YTEgMSAwIDEgMCAwIC4wNXptLTIuODkgMy4zMnYtNS4xNGguODl2LjQ3YTEuNDkgMS40OSAwIDAgMSAxLjE2LS41NCAxLjc5IDEuNzkgMCAwIDEgMS43NiAxLjgyVjEyYTEuODIgMS44MiAwIDAgMS0xLjc1IDEuODkgMS40NCAxLjQ0IDAgMCAxLTEuMTEtLjQ5djEuOTJaTTIzLjgyIDEyYTEgMSAwIDEgMC0xLjA1IDEuMDVoLjA1YTEgMSAwIDAgMCAxLTF6bTAgMS44M3YtLjQ4YTEuNDYgMS40NiAwIDAgMS0xLjE1LjU0IDEuNzkgMS43OSAwIDAgMS0xLjc2LTEuODJWMTJhMS44MiAxLjgyIDAgMCAxIDEuNzUtMS44OSAxLjQ1IDEuNDUgMCAwIDEgMS4xMy41M3YtLjQ2aC45djMuNjVabS04LjY3LTMuMjlhLjkxLjkxIDAgMCAxIC43OS0uNDMuOS45IDAgMCAxIC4zOS4wOHYuOTRhMS4xNSAxLjE1IDAgMCAwLS42NS0uMTcuNjQuNjQgMCAwIDAtLjUuNzF2Mi4xNmgtLjkzdi0zLjY1aC45WiIvPjwvc3ZnPg==";
;// ../../packages/js/onboarding/src/images/payment-methods/affirm.svg
const affirm_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cGF0aCBmaWxsPSIjZmZmIiBkPSJNMCAwaDY0djQwSDB6Ii8+PHBhdGggZmlsbD0iI2ZmZiIgZD0iTTUzIDEwLjYySDExdjE2Ljc2aDQyeiIvPjxwYXRoIGZpbGw9IiMxMDE4MjAiIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTEzLjc1NCAyNS45MzVjLS41MiAwLS43ODQtLjI1Ni0uNzg0LS42NzYgMC0uNzg0Ljg3NC0xLjA0OCAyLjQ2OS0xLjIxOCAwIDEuMDQ1LS43MDcgMS44OTQtMS42OSAxLjg5NHptLjY4Ni01Ljg3NWMtMS4xNCAwLTIuNDUuNTM2LTMuMTYyIDEuMTAzbC42NSAxLjM3MmMuNTctLjUyMiAxLjQ5My0uOTcgMi4zMjUtLjk3Ljc5IDAgMS4yMjguMjY1IDEuMjI4Ljc5OSAwIC4zNTctLjI5LjUzOS0uODM2LjYxLTIuMDQ1LjI2NS0zLjY0Ny44My0zLjY0NyAyLjQwNCAwIDEuMjQ5Ljg4OSAyLjAwNSAyLjI3OCAyLjAwNS45OTIgMCAxLjg3NC0uNTUxIDIuMjkzLTEuMjc1djEuMDc4aDEuODQ4VjIyLjY3YzAtMS44NjItMS4yOTItMi42MTMtMi45NzYtMi42MTN6bTE4LjU1MS4yMDN2Ni45MTVoMS45Nzh2LTMuMzMyYzAtMS41ODMuOTU4LTIuMDQ4IDEuNjI2LTIuMDQ4LjMtLjAwMy41OTUuMDg0Ljg0Ni4yNWwuMzYxLTEuODI4YTIuMiAyLjIgMCAwIDAtLjg4Mi0uMTZjLTEuMDE2IDAtMS42NTUuNDUtMi4wNzcgMS4zNjV2LTEuMTYyem0xMy45NzYtLjIwM2MtMS4wNDUgMC0xLjgyOC42MTctMi4yMzQgMS4yMTMtLjM3Ny0uNzctMS4xNzYtMS4yMTMtMi4xMzctMS4yMTMtMS4wNDQgMC0xLjc2OS41OC0yLjEwMyAxLjI0OHYtMS4wNDZoLTEuOTA3djYuOTE2aDEuOTh2LTMuNTZjMC0xLjI3NS42NjktMS44OTEgMS4yOTMtMS44OTEuNTY2IDAgMS4wODUuMzY1IDEuMDg1IDEuMzA5djQuMTQyaDEuOTc2di0zLjU2YzAtMS4yOTMuNjUzLTEuODkxIDEuMzA2LTEuODkxLjUyNCAwIDEuMDc4LjM4IDEuMDc4IDEuMjk1djQuMTU2aDEuOTc2di00Ljc4MWMwLTEuNTUzLTEuMDQ2LTIuMzM3LTIuMzA5LTIuMzM3bS0xOC43OTIuMjAzaC0xLjc5MnYtLjcwMmMwLS45MTYuNTIzLTEuMTc3Ljk3Mi0xLjE3Ny4zMDguMDA1LjYxLjA4Ljg4Mi4yMjFsLjYxLTEuMzk1cy0uNjE4LS40MDMtMS43NDItLjQwM2MtMS4yNjQgMC0yLjcwMi43MTItMi43MDIgMi45NDh2LjUwOGgtMi45OTR2LS43MDJjMC0uOTE2LjUyMi0xLjE3Ny45NzMtMS4xNzcuMzA3IDAgLjYxLjA3Ni44ODIuMjIxbC42MS0xLjM5NWMtLjM2NC0uMjEyLS45NS0uNDAzLTEuNzQyLS40MDMtMS4yNjQgMC0yLjcwMS43MTItMi43MDEgMi45NDh2LjUwOEgxOC4yOXYxLjUyNWgxLjE0OHY1LjM5aDEuOTc2di01LjM5aDIuOTk3djUuMzloMS45NzZ2LTUuMzloMS43OTJ6IiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjMTAxODIwIiBkPSJNMzEuMzMyIDIwLjI2M2gtMS45NzR2Ni45MTJoMS45NzR6Ii8+PHBhdGggZmlsbD0iIzRBNEFGNCIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMjkuNDMgMTkuMDg4aDEuOTM0YzEuMTI4LTMuNTQ3IDQuOTU1LTYuNjY1IDkuNTA3LTYuNjY1IDUuNTM1IDAgMTAuMzE5IDQuMjE1IDEwLjMxOSAxMC43NzVhMTMuNSAxMy41IDAgMCAxLS41NSAzLjk4aDEuODc4bC4wMTgtLjA2NWExNiAxNiAwIDAgMCAuNDY1LTMuOTFjMC03LjMxNS01LjMzMi0xMi41OC0xMi4xMjYtMTIuNTgtNS4zMzggMC0xMC4wOTUgMy43MDQtMTEuNDQzIDguNDY3eiIgY2xpcC1ydWxlPSJldmVub2RkIi8+PC9zdmc+";
;// ../../packages/js/onboarding/src/images/payment-methods/klarna.svg
const klarna_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cGF0aCBmaWxsPSIjRkZBOENEIiBkPSJNMCAwaDY0djQwSDB6Ii8+PGcgdHJhbnNmb3JtPSJ0cmFuc2xhdGUoLTguNDMyODM1ODIwODk2IC02Ljg2NTYzMTM0MzI4NCkgc2NhbGUoMC4yNjg2NTY3MTY0MTgpIj48cGF0aCBmaWxsPSIjMEIwNTFEIiBkPSJNMjMyLjM3MSAxMTUuNjgxYy00LjY3NCAwLTguMzE4LTMuODk0LTguMzE4LTguNjIzIDAtNC43MjkgMy42NDQtOC42MjI2IDguMzE4LTguNjIyNiA0LjY3NCAwIDguMzE4IDMuODkzNiA4LjMxOCA4LjYyMjYgMCA0LjcyOS0zLjY0NCA4LjYyMy04LjMxOCA4LjYyM1ptLTIuMzM3IDkuMTA5YzMuOTg3IDAgOS4wNzQtMS41MyAxMS44OTItNy41MWwuMjc1LjEzOWMtMS4yMzcgMy4yNjgtMS4yMzcgNS4yMTYtMS4yMzcgNS43MDJ2Ljc2NUgyNTFWOTAuMjI5OWgtMTAuMDM2di43NjQ5YzAgLjQ4NjggMCAyLjQzMzggMS4yMzcgNS43MDIxbC0uMjc1LjEzOTFjLTIuODE4LTUuOTgwMy03LjkwNS03LjUxMDEtMTEuODkyLTcuNTEwMS05LjU1NSAwLTE2LjI5MiA3LjY0OTItMTYuMjkyIDE3LjczMjEgMCAxMC4wODMgNi43MzcgMTcuNzMyIDE2LjI5MiAxNy43MzJabS0zMy43NTItMzUuNDY0MWMtNC41MzcgMC04LjExMiAxLjU5OTQtMTAuOTk5IDcuNTEwMWwtLjI3NS0uMTM5MWMxLjIzOC0zLjI2ODMgMS4yMzgtNS4yMTUzIDEuMjM4LTUuNzAyMXYtLjc2NDloLTEwLjAzN3YzMy42NTYxaDEwLjMxMnYtMTcuNzMyYzAtNC42NTkgMi42OC03LjU3OTYgNy4wMTEtNy41Nzk2IDQuMzMxIDAgNi40NjIgMi41MDM2IDYuNDYyIDcuNTEwNnYxNy44MDFoMTAuMzExdi0yMS40MTdjMC03LjY0OTYtNS45MTItMTMuMTQzMS0xNC4wMjMtMTMuMTQzMVptLTM0Ljk5IDcuNTEwMS0uMjc1LS4xMzkxYzEuMjM4LTMuMjY4MyAxLjIzOC01LjIxNTMgMS4yMzgtNS43MDIxdi0uNzY0OWgtMTAuMDM2djMzLjY1NjFoMTAuMzExbC4wNjktMTYuMjAyYzAtNC43MjkgMi40NzQtNy41OCA2LjUzLTcuNTggMS4xIDAgMS45OTMuMTM5IDMuMDI1LjQxN1Y5MC4yMjk5Yy00LjUzNy0uOTczNS04LjU5My43NjQ5LTEwLjg2MiA2LjYwNjFabS0zMi43ODkgMTguODQ1Yy00LjY3NSAwLTguMzE4LTMuODk0LTguMzE4LTguNjIzIDAtNC43MjkgMy42NDMtOC42MjI2IDguMzE4LTguNjIyNiA0LjY3NCAwIDguMzE3IDMuODkzNiA4LjMxNyA4LjYyMjYgMCA0LjcyOS0zLjY0MyA4LjYyMy04LjMxNyA4LjYyM1ptLTIuMzM3IDkuMTA5YzMuOTg3IDAgOS4wNzMtMS41MyAxMS44OTItNy41MWwuMjc1LjEzOWMtMS4yMzggMy4yNjgtMS4yMzggNS4yMTYtMS4yMzggNS43MDJ2Ljc2NWgxMC4wMzdWOTAuMjI5OWgtMTAuMDM3di43NjQ5YzAgLjQ4NjggMCAyLjQzMzggMS4yMzggNS43MDIxbC0uMjc1LjEzOTFjLTIuODE5LTUuOTgwMy03LjkwNS03LjUxMDEtMTEuODkyLTcuNTEwMS05LjU1NiAwLTE2LjI5MiA3LjY0OTItMTYuMjkyIDE3LjczMjEgMCAxMC4wODMgNi43MzYgMTcuNzMyIDE2LjI5MiAxNy43MzJabS0zMC42NTkyLS45MDRoMTAuMzExMlY3NS4yMDk3SDk1LjUwNjh2NDguNjc2M1ptLTcuNTYxNS00OC42NzYzSDc3LjQyNzhjMCA4LjY5MjItNS4yOTMgMTYuNDgwNS0xMy4zMzU4IDIyLjA0MzVsLTMuMTYyMSAyLjIyNTJWNzUuMjA5N0g1MHY0OC42NzYzaDEwLjkyOTlWOTkuNzU2NmwxOC4wNzkgMjQuMTI5NGgxMy4zMzU4TDc0Ljk1MzEgMTAwLjhjNy45MDUzLTUuNzcyIDEzLjA2MDktMTQuNzQyNCAxMi45OTIyLTI1LjU5MDNaIi8+PC9nPjwvc3ZnPgo=";
;// ../../packages/js/onboarding/src/images/payment-methods/ideal.svg
const ideal_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIxOCIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTIgLTIgMjQgMjIiPjxnIGNsaXAtcGF0aD0idXJsKCNhKSI+PHBhdGggZmlsbD0iI2ZmZiIgZD0iTTAgMS4zMDV2MTVhMS4zMSAxLjMxIDAgMCAwIDEuMzA1IDEuMzA1aDguOTYyYzYuNzc1IDAgOS43MTItMy43OTIgOS43MTItOC44MjVDMTkuOTggMy43OCAxNy4wNDIgMCAxMC4yNjcgMEgxLjMwNUExLjMxIDEuMzEgMCAwIDAgMCAxLjMwNSIvPjxwYXRoIGZpbGw9IiNDMDYiIGQ9Ik01Ljk5OCAzLjY4MXYxMS4wODNoNC44MjRjNC4zOCAwIDYuMjc5LTIuNDc0IDYuMjc5LTUuOTcyIDAtMy4zNDgtMS45LTUuOTQ2LTYuMjgtNS45NDZINi44MzVhLjgzNy44MzcgMCAwIDAtLjgzNi44MzUiLz48cGF0aCBmaWxsPSIjMDAwIiBkPSJNMTAuMjY3IDE2LjQxNkgyLjQ3NGExLjI1NCAxLjI1NCAwIDAgMS0xLjI1My0xLjI1NFYyLjQ1NGMwLS42OTIuNTYtMS4yNTMgMS4yNTMtMS4yNTNoNy43OTNjNy4zOTUgMCA4LjQ5OCA0Ljc1OCA4LjQ5OCA3LjU5MSAwIDQuOTE1LTMuMDIyIDcuNjI0LTguNDk4IDcuNjI0TTIuNDc0IDEuNjE5YS44MzMuODMzIDAgMCAwLS44MzYuODM1djEyLjcwOGMwIC40NjQuMzcyLjgzNi44MzYuODM2aDcuNzkzYzUuMjA5IDAgOC4wOC0yLjU1OSA4LjA4LTcuMjA2IDAtNi4yNC01LjA2NC03LjE3My04LjA4LTcuMTczeiIvPjxwYXRoIGZpbGw9IiNmZmYiIGQ9Ik03LjY5NSA3LjI5N3EuMjUzIDAgLjQ3Ny4wNzljLjE1LjA1Mi4yNzQuMTM3LjM4NS4yNDFxLjE1Ny4xNjguMjU1LjQwNS4wODkuMjQzLjA5MS41NzQtLjAwMi4yOTItLjA3Mi41MzVhMS4zIDEuMyAwIDAgMS0uMjIyLjQyNSAxLjEgMS4xIDAgMCAxLS4zNzIuMjggMS4zIDEuMyAwIDAgMS0uNTI4LjEwNUg2LjU2NlY3LjI5aDEuMTN6bS0uMDM5IDIuMTZhLjguOCAwIDAgMCAuMjQ4LS4wMzguNS41IDAgMCAwIC4yMS0uMTM4LjguOCAwIDAgMCAuMTUtLjI0OGMuMDM4LS4xMDQuMDU4LS4yMjEuMDU4LS4zNzIgMC0uMTMtLjAxMy0uMjU0LS4wNC0uMzU5YS43LjcgMCAwIDAtLjEzLS4yNzQuNi42IDAgMCAwLS4yMzUtLjE3NiAxIDEgMCAwIDAtLjM1OS0uMDU5aC0uNDE3djEuNjcxaC41MTV6bTMuNjA0LTIuMTZ2LjQ5SDkuODYxdi41NjhoMS4yODZ2LjQ1SDkuODYydi42NDZoMS40M3YuNDloLTIuMDFWNy4yOWgxLjk3N3ptMS45OTcgMCAuOTkyIDIuNjVoLS42MDdsLS4yMDMtLjU4N2gtLjk5MmwtLjIwOS41ODdoLS41ODdsLjk5OS0yLjY1em0uMDMyIDEuNjI1LS4zMzMtLjk3MmgtLjAwNmwtLjM0Ni45NzJ6bTEuOTA2LTEuNjI1djIuMTZoMS4yOTJ2LjQ5aC0xLjg3M3YtMi42NXoiLz48cGF0aCBmaWxsPSIjMDAwIiBkPSJNMy44MTggOS44NDNhMS4yMiAxLjIyIDAgMSAwIDAtMi40NDEgMS4yMiAxLjIyIDAgMCAwIDAgMi40NG0uOTIxIDQuOTIyYTEuODQ1IDEuODQ1IDAgMCAxLTEuODQ4LTEuODQ3di0xLjQ0MmEuOTI2LjkyNiAwIDEgMSAxLjg1NCAwdjMuMjl6Ii8+PC9nPjxkZWZzPjxjbGlwUGF0aCBpZD0iYSI+PHBhdGggZmlsbD0iI2ZmZiIgZD0iTTAgMGgxOS45Nzl2MTcuNjFIMHoiLz48L2NsaXBQYXRoPjwvZGVmcz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/payment-methods/bancontact.svg
const bancontact_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA3NTguMzU2IDU2Ny40MzkiPjxkZWZzPjxsaW5lYXJHcmFkaWVudCBpZD0iYSIgeDE9IjE3OC4yNyIgeDI9IjM2Mi41MSIgeTE9IjI4My43OTkiIHkyPSIyMTUuMzY4IiBncmFkaWVudFVuaXRzPSJ1c2VyU3BhY2VPblVzZSI+PHN0b3Agb2Zmc2V0PSIwIiBzdG9wLWNvbG9yPSIjMDA1YWI5Ii8+PHN0b3Agb2Zmc2V0PSIxIiBzdG9wLWNvbG9yPSIjMWUzNzY0Ii8+PC9saW5lYXJHcmFkaWVudD48bGluZWFyR3JhZGllbnQgaWQ9ImIiIHgxPSIzOTQuNDI4IiB4Mj0iNTkwLjA1MyIgeTE9IjIzNy4zMDUiIHkyPSIxNzAuNTYyIiBncmFkaWVudFVuaXRzPSJ1c2VyU3BhY2VPblVzZSI+PHN0b3Agb2Zmc2V0PSIwIiBzdG9wLWNvbG9yPSIjZmJhOTAwIi8+PHN0b3Agb2Zmc2V0PSIxIiBzdG9wLWNvbG9yPSIjZmZkODAwIi8+PC9saW5lYXJHcmFkaWVudD48L2RlZnM+PHBhdGggZmlsbD0iI2ZmZiIgZD0iTTkzLjg1NSA3Mi43NThINjY0LjVhMjEuMDk2IDIxLjA5NiAwIDAgMSAyMS4wOTYgMjEuMDk3djM3OS43M2EyMS4wOTYgMjEuMDk2IDAgMCAxLTIxLjA5NiAyMS4wOTZIOTMuODU1YTIxLjA5NiAyMS4wOTYgMCAwIDEtMjEuMDk3LTIxLjA5NlY5My44NTVhMjEuMDk2IDIxLjA5NiAwIDAgMSAyMS4wOTctMjEuMDk3Ii8+PHBhdGggZmlsbD0iIzFlMzc2NCIgZD0iTTEyNy4zMjggNDM4Ljg2NXYtNzIuNzU4aDIyLjQ1MWMxNi4zMiAwIDI2LjgxNyA2LjEzMiAyNi44MTcgMTguODEzIDAgNy4xNzItMy4zMjYgMTIuMTYxLTguMDAzIDE1LjA3MSA2Ljc1NiAzLjExOCAxMC43MDUgOS4xNDcgMTAuNzA1IDE3LjM1OCAwIDE0LjY1Ni0xMC43MDUgMjEuNTE2LTI3LjMzNiAyMS41MTZabTE0LjQ0OC00Mi41MTJoMTAuNzA2YzYuNTQ4IDAgOS4zNTUtMy4yMjIgOS4zNTUtOS4xNDYgMC02LjM0MS01LjA5NC04LjQyLTExLjk1NC04LjQyaC04LjEwN1ptMCAyOS44MzFoOC45MzljOC43MyAwIDEzLjgyNC0yLjE4MyAxMy44MjQtOS4wNDIgMC02Ljc1Ni00LjM2NS05LjU2My0xMi41NzctOS41NjNoLTEwLjE4NlptNjUuNTQgMTMuOTI4Yy0xNC4yNCAwLTIxLjQxMi02Ljk2My0yMS40MTItMTYuMzE4IDAtMTAuMjkgOC40Mi0xNi4zMiAyMC44OTMtMTYuNDIzYTY1IDY1IDAgMCAxIDkuMjUuODMydi0yLjQ5NWMwLTYuMzQtMy42MzgtOS4zNTUtMTAuNjAyLTkuMzU1YTM2LjUgMzYuNSAwIDAgMC0xMy43MiAyLjQ5NWwtMi41OTgtMTEuMjI1YzQuNDctMS44NzIgMTEuNjQxLTMuMTE5IDE3Ljk4MS0zLjExOSAxNS4yOCAwIDIyLjg2NyA4LjEwOCAyMi44NjcgMjIuMTR2MjguODk1Yy00LjI2MSAyLjE4My0xMi4yNjUgNC41NzMtMjIuNjU5IDQuNTczbTguNzMxLTExLjc0NXYtMTEuMTIyYTM1IDM1IDAgMCAwLTcuMzgtLjgzMWMtNC43OCAwLTguNTIzIDEuODctOC41MjMgNi43NTYgMCA0LjM2NiAzLjExOSA2LjY1MiA4LjYyNyA2LjY1MmExNi4zIDE2LjMgMCAwIDAgNy4yNzYtMS40NTVtMjQuMDI3IDEwLjQ5OHYtNDkuNzg4YTYzLjUgNjMuNSAwIDAgMSAyMy40OS00LjU3M2MxNS4xNzYgMCAyMy45MDcgNy40ODQgMjMuOTA3IDIxLjMwOHYzMy4wNTNoLTE0LjM0NHYtMzIuMDE0YzAtNy4xNzItMy4zMjYtMTAuNDk4LTkuNjY3LTEwLjQ5OGEyMS44IDIxLjggMCAwIDAtOS4xNDYgMS44NzF2NDAuNjQxWm05Ny41MjQtNTEuMjQyLTIuNzAzIDExLjMyOWEzMS43IDMxLjcgMCAwIDAtMTEuNzQ1LTIuNTk5Yy04LjQyIDAtMTIuOTkzIDUuOTI1LTEyLjk5MyAxNS42OTYgMCAxMC43MDUgNC43ODEgMTYuMjE0IDEzLjcyIDE2LjIxNGEyOS40IDI5LjQgMCAwIDAgMTEuNTM4LTIuNzAybDIuMjg2IDExLjUzN2EzNSAzNSAwIDAgMS0xNC45NjcgMy4wMTRjLTE3LjI1NCAwLTI3LjIzMy0xMC43MDUtMjcuMjMzLTI3LjY0OCAwLTE2LjgzOCA5Ljg3NS0yNy45NiAyNi40MDItMjcuOTZhNDAuMSA0MC4xIDAgMCAxIDE1LjY5NSAzLjExOW0zMC45ODcgNTIuNDljLTE2LjAwNyAwLTI1Ljk4NS0xMS4xMjItMjUuOTg1LTI3Ljg1NyAwLTE2LjYzIDkuOTc4LTI3Ljc1MiAyNS45ODUtMjcuNzUyIDE2LjExIDAgMjUuODgxIDExLjEyMiAyNS44ODEgMjcuNzUyIDAgMTYuNzM1LTkuNzcgMjcuODU2LTI1Ljg4MSAyNy44NTZtMC0xMS44NWM3LjM4IDAgMTEuMjI1LTYuMTMyIDExLjIyNS0xNi4wMDcgMC05Ljc3LTMuODQ1LTE1LjkwMy0xMS4yMjUtMTUuOTAzLTcuMjc2IDAtMTEuMzMgNi4xMzMtMTEuMzMgMTUuOTAzIDAgOS44NzUgNC4wNTQgMTYuMDA3IDExLjMzIDE2LjAwN20zNC4xODIgMTAuNjAydi00OS43ODhhNjMuNSA2My41IDAgMCAxIDIzLjQ5LTQuNTczYzE1LjE3NSAwIDIzLjkwNyA3LjQ4NCAyMy45MDcgMjEuMzA4djMzLjA1M0g0MzUuODJWNDA2Ljg1YzAtNy4xNzItMy4zMjctMTAuNDk4LTkuNjY3LTEwLjQ5OGEyMS44IDIxLjggMCAwIDAtOS4xNDcgMS44NzF2NDAuNjQxWm03OS43NDUgMS4yNDdjLTEyLjM2OSAwLTE4LjcxLTYuNzU2LTE4LjcxLTIwLjQ3NnYtMjIuNDUxaC03LjA2N1YzODUuNzVoNy4wNjh2LTExLjUzN2wxNC4zNDQtLjcyOHYxMi4yNjVoMTEuNTM3djExLjQzNGgtMTEuNTM3djIyLjI0M2MwIDYuMDI5IDIuNDk0IDguODM1IDcuMTcyIDguODM1YTI1LjIgMjUuMiAwIDAgMCA1LjUwOC0uNjIzbC43MjggMTEuNTM3YTM5LjcgMzkuNyAwIDAgMS05LjA0My45MzVtMzYuMjA1IDBjLTE0LjI0IDAtMjEuNDEyLTYuOTYzLTIxLjQxMi0xNi4zMTggMC0xMC4yOSA4LjQyLTE2LjMyIDIwLjg5Mi0xNi40MjNhNjUgNjUgMCAwIDEgOS4yNS44MzJ2LTIuNDk1YzAtNi4zNC0zLjYzNy05LjM1NS0xMC42MDEtOS4zNTVhMzYuNSAzNi41IDAgMCAwLTEzLjcyIDIuNDk1bC0yLjU5OS0xMS4yMjVjNC40Ny0xLjg3MiAxMS42NDItMy4xMTkgMTcuOTgyLTMuMTE5IDE1LjI4IDAgMjIuODY3IDguMTA4IDIyLjg2NyAyMi4xNHYyOC44OTVjLTQuMjYyIDIuMTgzLTEyLjI2NSA0LjU3My0yMi42NTkgNC41NzNtOC43My0xMS43NDV2LTExLjEyMmEzNSAzNSAwIDAgMC03LjM3OS0uODMxYy00Ljc4MSAwLTguNTIzIDEuODctOC41MjMgNi43NTYgMCA0LjM2NiAzLjExOCA2LjY1MiA4LjYyNyA2LjY1MmExNi4zIDE2LjMgMCAwIDAgNy4yNzYtMS40NTVtNjMuMDA0LTQwLjc0NC0yLjcwMiAxMS4zMjlhMzEuNyAzMS43IDAgMCAwLTExLjc0NS0yLjU5OWMtOC40MiAwLTEyLjk5MyA1LjkyNS0xMi45OTMgMTUuNjk2IDAgMTAuNzA1IDQuNzgxIDE2LjIxNCAxMy43MiAxNi4yMTRhMjkuNCAyOS40IDAgMCAwIDExLjUzNy0yLjcwMmwyLjI4NyAxMS41MzdhMzUgMzUgMCAwIDEtMTQuOTY3IDMuMDE0Yy0xNy4yNTQgMC0yNy4yMzMtMTAuNzA1LTI3LjIzMy0yNy42NDggMC0xNi44MzggOS44NzUtMjcuOTYgMjYuNDAxLTI3Ljk2YTQwLjEgNDAuMSAwIDAgMSAxNS42OTUgMy4xMTltMzEuNTM3IDUyLjQ5Yy0xMi4zNyAwLTE4LjcxLTYuNzU3LTE4LjcxLTIwLjQ3N3YtMjIuNDUxaC03LjA2OFYzODUuNzVoNy4wNjh2LTExLjUzN2wxNC4zNDQtLjcyOHYxMi4yNjVoMTEuNTM4djExLjQzNGgtMTEuNTM4djIyLjI0M2MwIDYuMDI5IDIuNDk1IDguODM1IDcuMTcyIDguODM1YTI1LjIgMjUuMiAwIDAgMCA1LjUwOS0uNjIzbC43MjggMTEuNTM3YTM5LjcgMzkuNyAwIDAgMS05LjA0My45MzUiLz48cGF0aCBmaWxsPSJ1cmwoI2EpIiBkPSJNMjI3LjM4IDMyOS43MjhjNzUuOSAwIDExMy44NS01MC42IDE1MS44LTEwMS4ySDEyNy4zMjd2MTAxLjJaIi8+PHBhdGggZmlsbD0idXJsKCNiKSIgZD0iTTUzMC45OCAxMjcuMzI3Yy03NS45IDAtMTEzLjg1IDUwLjYtMTUxLjggMTAxLjJoMjUxLjg1di0xMDEuMloiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/payment-methods/eps.svg
const eps_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyNSIgaGVpZ2h0PSIxOCIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTYgMCAzNyAxOCI+PHBhdGggZmlsbD0iIzcxNzA2ZiIgZD0iTTIyLjAzNyA5LjI4NWgtMi4yMjZjLS4yNDcgMC0uNDQ5LS4yLS40NDktLjQ1cy4yMDItLjQ2OC40NS0uNDY4SDIzLjJ2LTEuNjloLTMuMzg4Yy0xLjE4MyAwLTIuMTQ2Ljk3NS0yLjE0NiAyLjE2N3MuOTYzIDIuMTY3IDIuMTQ1IDIuMTY3aDIuMTk2Yy4yNDggMCAuNDUuMTk4LjQ1LjQ0OHMtLjIwMi40MzMtLjQ1LjQzM0gxNy4zYy0uNC43NzEtLjc4OSAxLjQzMi0xLjU3OCAxLjc2M2g2LjMxNmMxLjE2My0uMDE3IDIuMTE0LTEuMDEyIDIuMTE0LTIuMTk0cy0uOTUtMi4xNi0yLjExNC0yLjE3NiIvPjxwYXRoIGZpbGw9IiM3MTcwNmYiIGQ9Ik0xMy41MDUgNi42NzdjLTEuODg3IDAtMy40MjMgMS41NjItMy40MjMgMy40ODJWMTcuNGgxLjcwOHYtMy43NDZoMS43MWMxLjg4NyAwIDMuNDE4LTEuNTgyIDMuNDE4LTMuNTAycy0xLjUyOC0zLjQ3NS0zLjQxNC0zLjQ3NW0wIDUuMjE1SDExLjc5di0xLjc0YzAtLjk3MS43NjYtMS43NjIgMS43MTUtMS43NjJzMS43MjEuNzkgMS43MjEgMS43NjJjMCAuOTczLS43NzIgMS43NC0xLjcyMSAxLjc0Ii8+PGcgZmlsbD0iI2M4MDM2ZiI+PHBhdGggZD0iTTQuNjc1IDEzLjY1NGMtMS42MTUgMC0yLjk3My0xLjE2Mi0zLjM0LTIuNjgyIDAgMC0uMTA2LS41MDItLjEwNi0uODMzcy4xLS44MzguMS0uODM4Yy4zNy0xLjUxNSAxLjcyNi0yLjY0NCAzLjMzOC0yLjY0NCAxLjg5NyAwIDMuNDUzIDEuNTU4IDMuNDUzIDMuNDc0di44NDNIMy4wODJjLjI5Ny41ODcuODk5LjkxOCAxLjU5My45MThoNC41MjlsLjAwNi00Ljk3YzAtLjc0LS42LTEuMzQ2LTEuMzMzLTEuMzQ2SDEuNDU4Yy0uNzMzIDAtMS4zMzMuNTg4LTEuMzMzIDEuMzI4djYuNDg3YzAgLjc0LjYgMS4zNjUgMS4zMzMgMS4zNjVoNi40MTljLjY1OCAwIDEuMjA3LS40NzcgMS4zMTMtMS4xMDJ6Ii8+PHBhdGggZD0iTTQuNjY3IDguMzA2Yy0uNjkgMC0xLjI5Mi40MjgtMS41OS45NzloMy4xODFjLS4yOTgtLjU1MS0uOS0uOTc5LTEuNTktLjk3OW0yLjkwNi00Ljg0QzcuNTc0IDEuODgzIDYuMjczLjYgNC42NjcuNiAzLjA4Ny42IDEuODAzIDEuODQxIDEuNzYgMy4zODh2Ljg4MWMwIC4xMDMuMDgzLjIwNS4xODguMjA1aDEuMDdjLjEwNCAwIC4xOTYtLjEwMi4xOTYtLjIwNXYtLjgwM2MwLS43OS42NTEtMS40MzMgMS40NTMtMS40MzNzMS40NTQuNjQzIDEuNDU0IDEuNDMzdi44MDNjMCAuMTAzLjA4NS4yMDUuMTkuMjA1aDEuMDdjLjEwNCAwIC4xOTMtLjEwMi4xOTMtLjIwNXoiLz48L2c+PC9zdmc+";
;// ../../packages/js/onboarding/src/images/payment-methods/becs.svg
const becs_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyOSIgaGVpZ2h0PSIxNCIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTQgLTIgMzUgMTgiPjxwYXRoIGZpbGw9IiM3NTc1NzUiIGQ9Ik0yOC4zMzIgMTMuNjg0Yy0uNjQyIDAtLjkwNS0uMjI1LS45MDUtLjc4N3YtMS42ODloLS40NTZ2LS40NmguNDU2di0uNzM1aC41OTR2LjczNmguNjI1di40NTloLS42MjV2MS41NWMwIC4zMTQuMTE4LjQ0My40MDUuNDQzLjA4OSAwIC4xNC0uMDAzLjIyLS4wMTF2LjQ2NWEyIDIgMCAwIDEtLjMxNC4wM20tMi4wMTctMy40NTdhLjM2NS4zNjUgMCAwIDEtLjM2NS0uMzYzLjM2Ni4zNjYgMCAwIDEgLjczIDAgLjM2Ny4zNjcgMCAwIDEtLjM2NS4zNjNtLS4yOTMgMy40MzdWMTAuNzVoLjU4djIuOTE2em0tMS42OTQuMDQ5Yy0uNDA5IDAtLjcyOC0uMTg4LS44OTctLjUwOGgtLjA0M3YuNDZoLS41ODNWOS42MDRoLjU4M3YxLjYwNmguMDQzYy4xNTUtLjMxNS40OTctLjUxMy44OTctLjUxMy43NCAwIDEuMjA4LjU4MiAxLjIwOCAxLjUwNnYuMDA2YzAgLjkxNS0uNDczIDEuNTA0LTEuMjA4IDEuNTA0bS0uMTY0LS40OTdjLjQ4NiAwIC43NzktLjM4Mi43NzktMS4wMDd2LS4wMDZjMC0uNjI1LS4yOTMtMS4wMDctLjc4LTEuMDA3cy0uNzg2LjM4NC0uNzg2IDEuMDA3di4wMDZjMCAuNjIzLjMgMS4wMDcuNzg3IDEuMDA3bS0zLjE0Mi41MDZjLS44NTQgMC0xLjM3LS41ODMtMS4zNy0xLjUwN3YtLjAwM2MwLS45MS41MjYtMS41MiAxLjM0LTEuNTJzMS4zMTMuNTg4IDEuMzEzIDEuNDY0di4yMDRoLTIuMDY4Yy4wMTEuNTU5LjMxNy44ODQuNzk4Ljg4NC4zNzMgMCAuNTk2LS4xODYuNjY2LS4zMzZsLjAxLS4wMjEuNTYyLS4wMDMtLjAwNS4wMjRjLS4wOTcuMzg0LS41LjgxNC0xLjI0Ny44MTRtLS4wMjctMi41NTJjLS4zOTggMC0uNjk5LjI3Mi0uNzUuNzc0aDEuNDgzYy0uMDQ2LS41MjEtLjMzOS0uNzc0LS43MzMtLjc3NG0tNC45NDkgMi40OTVWOS43OWgxLjRjMS4xNDggMCAxLjgyMy43MDkgMS44MjMgMS45MjZ2LjAwNWMwIDEuMjMtLjY3IDEuOTQ0LTEuODI0IDEuOTQ0em0uNjAxLS41MThoLjczMWMuODExIDAgMS4yNzgtLjUxOCAxLjI3OC0xLjQxOHYtLjAwNWMwLS44OTItLjQ3NS0xLjQxNi0xLjI3OC0xLjQxNmgtLjczem0tMi43MjYuNTM3Yy0uNjQyIDAtLjkwNS0uMjI1LS45MDUtLjc4N3YtMS42ODloLS40NTZ2LS40NmguNDU2di0uNzM1aC41OTR2LjczNmguNjI2di40NTloLS42MjZ2MS41NWMwIC4zMTQuMTE4LjQ0My40MDUuNDQzLjA4OSAwIC4xNC0uMDAzLjIyLS4wMTF2LjQ2NWMtLjA5My4wMTYtLjIuMDMtLjMxNC4wM20tMi44MzMuMDM3Yy0uODUxIDAtMS4zNzMtLjU4LTEuMzczLTEuNTIzdi0uMDA1YzAtLjkyNC41MTktMS41MDIgMS4zNy0xLjUwMi43MzMgMCAxLjE3MS40MTQgMS4yNTIuOTh2LjAxNGwtLjU1OS4wMDMtLjAwMy0uMDA4Yy0uMDY0LS4yODgtLjMtLjUwMi0uNjg3LS41MDItLjQ4NiAwLS43NzkuMzg2LS43NzkgMS4wMTV2LjAwNWMwIC42NDUuMjk4IDEuMDM3Ljc3OSAxLjAzNy4zNjUgMCAuNTktLjE2Ny42ODUtLjQ4MWwuMDA1LS4wMTNoLjU1OWwtLjAwNi4wMjRjLS4xMDUuNTY2LS41Mi45NTYtMS4yNDMuOTU2bS0yLjk4NCAwYy0uODU0IDAtMS4zNy0uNTgzLTEuMzctMS41MDd2LS4wMDNjMC0uOTEuNTI3LTEuNTIgMS4zNC0xLjUyczEuMzE0LjU4OCAxLjMxNCAxLjQ2NHYuMjA0SDcuMzE5Yy4wMS41NTkuMzE3Ljg4NC43OTcuODg0LjM3NCAwIC41OTctLjE4Ni42NjYtLjMzNmwuMDExLS4wMjEuNTYxLS4wMDMtLjAwNS4wMjRjLS4wOTcuMzg0LS41LjgxNC0xLjI0Ni44MTRtLS4wMjctMi41NTJjLS4zOTcgMC0uNjk4LjI3Mi0uNzUuNzc0SDguODFjLS4wNDUtLjUyMS0uMzM4LS43NzQtLjczMy0uNzc0bS0zLjEwNiAyLjQ5NVYxMC43NWguNTgzdi40NGguMDQzYy4xMDUtLjMwOS4zNzYtLjQ5MS43NjYtLjQ5MS4wOTQgMCAuMTk2LjAxMy4yNTUuMDI3di41MzdhMS41IDEuNSAwIDAgMC0uMzE1LS4wMzVjLS40NDUgMC0uNzQ5LjI3NC0uNzQ5LjY5NXYxLjc0M3ptLS45MTYtMy40MzdhLjM2NS4zNjUgMCAwIDEtLjM2NS0uMzYzLjM2Ni4zNjYgMCAwIDEgLjczIDAgLjM2Ny4zNjcgMCAwIDEtLjM2NS4zNjNtLS4yOTIgMy40MzdWMTAuNzVoLjU4djIuOTE2em0tMy43NjMgMFY5Ljc5aDEuNGMxLjE0OSAwIDEuODIzLjcwOSAxLjgyMyAxLjkyNnYuMDA1YzAgMS4yMy0uNjY5IDEuOTQ0LTEuODI0IDEuOTQ0em0uNjAyLS41MThoLjczYy44MTEgMCAxLjI3OC0uNTE4IDEuMjc4LTEuNDE4di0uMDA1YzAtLjg5Mi0uNDc1LTEuNDE2LTEuMjc4LTEuNDE2aC0uNzN6bTI0LjE1OS00Ljk5OXEtLjk1NyAwLTEuNjYzLS4yOC0uNzA2LS4yNzktMS4xMTMtLjc4NGEyLjE1IDIuMTUgMCAwIDEtLjQ1MS0xLjE5N2wtLjAwNi0uMDg2aDEuNjJsLjAwNS4wNTNhLjg2Ljg2IDAgMCAwIC4yNDUuNTFxLjIxOC4yMTYuNTc5LjM0LjM2MS4xMjIuODI5LjEyMy40NSAwIC43OS0uMTMuMzQtLjEyOC41MjktLjM1NGEuOC44IDAgMCAwIC4xOTUtLjUyNnYtLjAwNWEuNzIuNzIgMCAwIDAtLjMyMy0uNjEzcS0uMzE4LS4yMy0xLjA2OS0uMzgxbC0uODQ1LS4xNjdxLTEuMjUzLS4yNDctMS44Mi0uODEtLjU2Ny0uNTY1LS41NjgtMS40NDVWMi4zOXEwLS43Mi4zOTUtMS4yNTd0MS4wODUtLjgzMnEuNjktLjMgMS41OC0uMzAxLjkzNiAwIDEuNjA0LjI5NS42NzIuMjkgMS4wNTEuOC4zNzguNTA1LjQyOSAxLjE1NWwuMDA1LjA3aC0xLjU4bC0uMDExLS4wNjRhLjk1Ljk1IDAgMCAwLS4yNDUtLjQ4OSAxLjI2IDEuMjYgMCAwIDAtLjUxMi0uMzI4IDIgMiAwIDAgMC0uNzQtLjEyM3EtLjQxMiAwLS43MjQuMTE4LS4zMTEuMTE4LS40ODQuMzMzYS43Ni43NiAwIDAgMC0uMTcyLjV2LjAwNXEwIC4zNzYuMzExLjYxOC4zMTguMjM2IDEuMDI0LjM3NmwuODUyLjE2NnEuODUyLjE2NyAxLjM4NS40NTEuNTQuMjg1Ljc5Ni43MTVUMjggNS42MzR2LjAwNnEwIC43NjgtLjM5NSAxLjMzMi0uMzkuNTU4LTEuMTE5Ljg3LS43MjMuMzA2LTEuNzI1LjMwNm0tNy4zOTEgMHEtMS4xNjMgMC0yLjAwOS0uNDk0Yy0uODQ2LS40OTQtLjk5OC0uNzk5LTEuMzAyLTEuNDA3cS0uNDU2LS45MTQtLjQ1Ni0yLjE3di0uMDExcTAtMS4yNTcuNDU2LTIuMTdBMy4yNyAzLjI3IDAgMCAxIDE1LjM1Ni40OTRRMTYuMjAyIDAgMTcuMzcgMHEuOTUyIDAgMS43MDguMzYuNzY0LjM2IDEuMjMuOTk0LjQ2OC42MzMuNTQ2IDEuNDV2LjA3aC0xLjYzbC0uMDA2LS4wMzhhMS43NiAxLjc2IDAgMCAwLS45ODUtMS4yNzggMiAyIDAgMCAwLS44NjMtLjE4M3EtLjYzIDAtMS4wOS4zMjgtLjQ2Mi4zMjEtLjcxMy45MjktLjI0NS42LS4yNDUgMS40MzR2LjAxcTAgLjgyOC4yNDUgMS40MzUuMjUuNjA3LjcxMy45MzQuNDYxLjMyOCAxLjA5Ni4zMjguNDgzIDAgLjg2Mi0uMTY3LjM4NC0uMTcuNjM1LS40NzguMjU1LS4zMS4zMzktLjcyNWwuMDExLS4wNDhoMS42MzZ2LjA2NGEyLjgzIDIuODMgMCAwIDEtLjU1IDEuNDI0IDMuMTUgMy4xNSAwIDAgMS0xLjIxNC45NjFxLS43NS4zNDUtMS43MjUuMzQ0TTcuMzg3IDcuOTVWLjE5OGg1LjMydjEuMzM3aC0zLjY0djEuODdoMy40MzRWNC42NUg5LjA2N3YxLjk2aDMuNjR2MS4zNHptLTYuNTQ3IDBWNi43NGgyLjMzN3EuNzI5IDAgMS4xMDgtLjI5LjM4NC0uMjkuMzg0LS44NDN2LS4wMXEwLS4zNi0uMTc4LS42MDdhMS4wMyAxLjAzIDAgMCAwLS41MTgtLjM3IDIuNCAyLjQgMCAwIDAtLjgzNS0uMTNILjg0VjMuNDIxaDIuMTA0cS42NzkgMCAxLjA0LS4yNjMuMzYyLS4yNjMuMzYyLS43NDF2LS4wMXEwLS40NzMtLjMzNC0uNzM3LS4zMjgtLjI2OC0uOTMtLjI2OEguODRWLjE5OWgyLjY3MXEuNzg0IDAgMS4zMzYuMjM2LjU1NS4yMzEuODUxLjY2Ni4zLjQzLjMgMS4wMjZ2LjAxcTAgLjQxLS4xOTQuNzYzLS4xOS4zNTYtLjUxOC41OTFjLS4zMjguMjM1LS40NjUuMjU2LS43NC4yOTZ2LjA5NnEuNTM0LjAzOC45NDYuMjkuNDE3LjI1My42NTEuNjU2LjI0LjQwMi4yNC44OTd2LjAxcTAgLjY3Ny0uMzQgMS4xNzctLjMzNC40OTQtLjk1Ny43NjgtLjYxOC4yNjgtMS40OC4yNjh6bS0uODQgMFYuMTk4aDEuNjh2Ny43NXoiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/payment-methods/przelewy24.svg
const przelewy24_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIzMCIgaGVpZ2h0PSIxMCIgZmlsbD0ibm9uZSIgdmlld0JveD0iLTIgLTIgMzQgMTQiPjxnIGZpbGw9IiNkMTMyMzkiPjxwYXRoIGQ9Im02LjgzIDUuNzQyIDIuMzgtLjAwNC0uMDg2LjU0Mi0xLjk5MiAxLjg5NmgxLjY3bC0uMDk1LjU4MUg2LjI0OWwuMS0uNiAxLjkwNy0xLjgyOUg2LjczNHptLTIuNTk3LS45MjZhLjYuNiAwIDAgMC0uMjA3LS4xMyAyIDIgMCAwIDAtLjI3OC0uMDc2IDMgMyAwIDAgMC0uMzE3LS4wMzRjLS4wNzctLjAwNS0uMTI1LS4wMDUtLjEyNS0uMDA1SDEuNDkxTC44IDguNzU3aC42NDhsLjI1NC0xLjU1IDEuMjU4LjAwNXMuNDkuMDE5LjgzNi0uMTY0LjQ0MS0uNi40NDEtLjYuMDM5LS4xNTMuMDcyLS4zNDVhMTQgMTQgMCAwIDAgLjEwMS0uNjg3cy4wMS0uMDQzLjAxLS4xMWEuOC44IDAgMCAwLS4wODctLjM2NWMtLjAzMy0uMDQzLS4wNjItLjA4Ny0uMS0uMTI1bS0uNS43NGMwIC4wMDktLjA1Ny4zNDUtLjEzNC43NDMtLjAyOS4xNTQtLjE0NC4yMzYtLjI3OS4yNjQtLjIyLjA0OC0uNDYuMDM5LS40Ni4wMzlsLTEuMDUyLS4wMDUuMjMtMS4zOTIuOTUxLjAwNWguMTU0Yy4xIDAgLjIzNS4wMDQuMzUuMDE5LjA5Ni4wMTQuMTczLjAzMy4xOTcuMDYyYS4yNC4yNCAwIDAgMSAuMDQ4LjE0Yy4wMDUuMDYyLS4wMDUuMTItLjAwNS4xMjRtOC42OTktLjk4NGguNjI0bC0uNjk2IDQuMTg2aC0uNjI0em0zLjMyOCAxLjE3MS42LS4wMDQuMjEgMi4xMjYuOTE4LTIuMTI2aC43MzlsLjIxNiAyLjEzNi45MTctMi4xMzZoLjYyNGwtMS4zMiAzLjAyaC0uNzM1bC0uMjExLTIuMTEzLS45MzEgMi4xMTJoLS43MnptLTQuNDc1LjAyNWMtLjE3My0uMDU4LS40NzUtLjA2OC0uNzM1LS4wNjgtLjI1LjAwNS0uMzYuMDE1LS40NTYuMDM0IDAgMC0uNDQxLjA2Mi0uNjkxLjM3NHMtLjMyNi45OS0uMzI2Ljk5LS4xNS43NDgtLjEwNi45OTguMTIuNDguNDAzLjU5LjUyMy4xMDYuNTIzLjEwNi41MDQuMDM4Ljg4NC0uMDQ4LjU4LS4zNTUuNTgtLjM1NS4wOTItLjExNS4xNTQtLjI1NWMuMDYzLS4xMzkuMDgyLS4yMy4wODctLjI0NWwuMDM4LS4xNjNoLS42NDhzLS4wMzQuNDI4LS4zODQuNDY2LS41MzMuMDI0LS42MDUuMDJjLS4wNjctLjAwNi0uNDQyLjAxNC0uNDEzLS4yOTl2LS4wMTljLjAxNS0uMzU1LjA1OC0uNDQ2LjA1OC0uNDQ2bDIuMDMtLjAwNS4wODctLjUwNGMuMTEtLjU3MS4wMzgtMS4wMDMtLjQ4LTEuMTcxbS0uMTQgMS4wOTlIOS43NTRsLjA1My0uMjJzLjA0OC0uMTc0LjE0NC0uMjQ2LjIyMS0uMDg2LjMzNi0uMDk2LjQyMy0uMDMzLjY3Ny4wMmMuMDgyLjAxNC4xNjMuMDYyLjE4My4xMzQuMDUyLjE1OCAwIC40MDggMCAuNDA4Ii8+PHBhdGggZD0iTTkuNjA1IDcuODk4di4wMTRjLS4wMDUuMDI0IDAtLjAxNCAwLS4wMTRtNS41MDYtMi4xMzFjLS4xNzMtLjA1OC0uNDc1LS4wNjgtLjczNC0uMDY4LS4yNS4wMDUtLjM2LjAxNS0uNDU2LjAzNCAwIDAtLjQ0Mi4wNjItLjY5Mi4zNzRzLS4zMjYuOTktLjMyNi45OS0uMTQ5Ljc0OC0uMTA2Ljk5OC4xMi40OC40MDMuNTkuNTI0LjEwNi41MjQuMTA2LjUwNC4wMzguODgzLS4wNDhjLjM4LS4wOTEuNTgxLS4zNTUuNTgxLS4zNTVzLjA5MS0uMTE1LjE1NC0uMjU1Yy4wNjItLjEzOS4wODEtLjIzLjA4Ni0uMjQ1bC4wMzgtLjE2M2gtLjY0OHMtLjAzMy40MjgtLjM4NC40NjZjLS4zNS4wMzgtLjUzMy4wMjQtLjYwNS4wMjQtLjA2Ny0uMDA1LS40NDEuMDE0LS40MTMtLjI5OHYtLjAxOWMuMDE1LS4zNTUuMDU4LS40NDYuMDU4LS40NDZsMi4wMy0uMDA1LjA4Ny0uNTA0Yy4xMS0uNTcyLjA0My0xLjAwOC0uNDgtMS4xNzZtLS4xNCAxLjA5OUgxMy41OGwuMDUyLS4yMnMuMDQ4LS4xNzQuMTQ0LS4yNDZjLjA5Ny0uMDcyLjIyMS0uMDg2LjMzNy0uMDk2cy40MjItLjAzMy42NzYuMDJjLjA4Mi4wMTQuMTY0LjA2Mi4xODMuMTM0LjA1My4xNTggMCAuNDA4IDAgLjQwOE0yMC43IDUuNzQzbC4zOTggMi4yMDggMS4xMjgtMi4yMDguNjM0LjAwNC0xLjYyOCAzLjE1NHMtLjI5My41NzItLjQ3NS43MTZjLS4xODMuMTQ0LS4yOTMuMjExLS40NDIuMjI1cy0uMjExLjAyNC0uMzUgMGwtLjE1NC0uMDI4LjA5Ni0uNTYycy4yNTUuMDQ4LjQwMy0uMDE0Yy4xNS0uMDU4LjI3LS4zMTcuMjctLjMxN2wuMDc2LS4xMy0uNTktMy4wNTh6Ii8+PC9nPjxwYXRoIGZpbGw9IiNiM2IyYjEiIGQ9Ik0yMy4wOTUgNi4wNGguNjUzbC4wMzgtLjI1NHMuMDcyLS40NjEuMjI2LS41NDhhLjguOCAwIDAgMSAuMjI1LS4wNzJjLjE3My0uMDI4LjM5LS4wMzMuNTY3LS4wMjguMjc0LjAxLjM3NC4wMTQuNjUzLjA0My4yNzguMDMzLjIwNi4yOTcuMjA2LjI5N2wtLjA1My4zOTlzLS4wMjQuMTc4LS4wODYuMjg4Yy0uMDU4LjEtLjIxMS4xNjgtLjMwMi4xOTctLjIxNi4wNzItLjk1Ni4yNTktLjk1Ni4yNTlsLS41OC4xNjhzLS4zNTYuMTA2LS41NTguMzIyYTEuMyAxLjMgMCAwIDAtLjMwNy42MDVjLS4wMjkuMTMtLjE4MiAxLjAzNy0uMTgyIDEuMDM3aDMuMTM1bC4xMDUtLjYyNS0yLjQ3Ny4wMDUuMDQzLS4yNTRzLjAzLS4yNjQuMTM1LS4zNWMuMDMzLS4wMy4wNDgtLjA2My4yNS0uMTM1LjEyLS4wNDMuNTIzLS4xNDkuNTIzLS4xNDlsLjkzNi0uMjU0cy41MDktLjEzLjcxLS40MTNjLjIwMi0uMjc5LjI3OS0uODEyLjI3OS0uODEycy4wNTMtLjUxOC4wMTQtLjY4MWEuNzUuNzUgMCAwIDAtLjM3OS0uNDQyYy0uMTg3LS4wODItLjM4LS4xMzQtLjk0Ni0uMTI1LS41NjIuMDEtLjg0NS4wMzQtMS4xMjguMTQtLjI4OC4xMDUtLjQ1MS4yOTctLjU1Ny41NjYtLjEyLjI2NC0uMTg3LjgxNi0uMTg3LjgxNm01LjkgMS4xNjcuNDQyLTIuNjMxaC0uNzc4bC0yLjQyNCAyLjYwMi0uMTEuNjU4aDIuMTE2bC0uMTUzLjkyNmguNjUzbC4xNTMtLjkyNmguNmwuMTA2LS42M3ptLS42NDMgMGgtMS4zNjhsMS42NjUtMS43Nzd6TTUuNjA2IDQuOTE3aDEuOTk3cy40NDYtLjM2Ljc2My0uNTk2Yy4zMTctLjIzLjg5OC0uNi44OTgtLjZsLTEuMTI4LS41MjhzLS45NTYuNTktMS4zNTkuODdjLS4zOTQuMjU4LTEuMTcxLjg1NC0xLjE3MS44NTRtNC4yODctMS41NjUtLjkyNy0uNjI0cy44MzUtLjQ3NiAxLjk1NC0uOTIyYTI4IDI4IDAgMCAxIDEuNzEtLjYzbC4xODYuODg0cy0xLjA3LjM2LTEuNjg1LjY0OGMtLjYzNC4yNzQtMS4yMzguNjQ0LTEuMjM4LjY0NG0zLjYxLTEuNDg0TDEzLjM0Ljk2NnMxLjE0Mi0uMzAzIDIuMTg5LS41QzE2LjU3NS4yNyAxNy45NjMuMTc4IDE3Ljk2My4xNzhsLS40NjEgMS4zOTdzLTEuMjItLjE2OC0yLjM2Ny0uMDFhMTMgMTMgMCAwIDAtMS42MzIuMzAzbTQuNzI5LS4xNzMuNzczLTEuNTVzMS42OS0uMDM0IDMuMTQ5LjE5MmMxLjQ2LjIyNSAyLjc5NC41NzEgMi43NjUuNTg1bC0zLjcwMSAxLjkzNXMtLjg2NC0uNTQ3LTEuOTQtLjg4M2MtLjYwNS0uMTc4LTEuMDQ2LS4yNzktMS4wNDYtLjI3OW0zLjY1MyAxLjU4NS44MTEuNjE5aDYuNjgzcy0uMDE0LS4yMTYtLjE5Mi0uNTIzYy0uMTEtLjE5Mi0uMzEyLS4zOTQtLjUyMy0uNjA1YTUuNSA1LjUgMCAwIDAtLjYxNS0uNDY2Yy0uNTktLjM4NC0uOTIxLS41MzMtMS41MzEtLjgwNnoiLz48cGF0aCBmaWxsPSIjZDEzMjM5IiBkPSJNNi4wMzggNS43MzhjLS4yNSAwLS40OS4xLS42OTIuMjFsLjAzNC0uMjFoLS42NjNsLS41MzIgMy4wMDVoLjY2N2wuMjkzLTEuNjY2Yy4wNjItLjMzNi4zMTItLjc1NC44MDYtLjc1NGguMzQ2bC4xMDYtLjU4NXoiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/payment-methods/grabpay.svg
const grabpay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHhtbDpzcGFjZT0icHJlc2VydmUiIHdpZHRoPSI2NCIgdmlld0JveD0iMCAwIDM0IDIxLjIiPjxwYXRoIGZpbGw9IiMwMEIxNEYiIGQ9Ik0zMi40IDIxLjJIMS42Yy0uOSAwLTEuNi0uNy0xLjYtMS42di0xOEMwIC43LjcgMCAxLjYgMGgzMC44Yy45IDAgMS42LjcgMS42IDEuNnYxOGMwIC45LS43IDEuNi0xLjYgMS42Ii8+PGcgZmlsbD0iI0ZGRiI+PHBhdGggZD0iTTExLjMgMTAuNHYuM2MwIDEuOC43IDMuNCAxLjkgNC42czIuOCAxLjkgNC41IDEuOWMxLjQgMCAyLjYtLjMgMy43LS45LjktLjUgMS4yLTEgMS4zLTEuMVY5LjhoLTUuMnYxaDQuMnY0LjFjLS41LjUtMS42IDEuMy0zLjkgMS4zLTEuNSAwLTIuOC0uNi0zLjktMS42LTEtMS0xLjYtMi40LTEuNi0zLjl2LS4zYzAtMS40LjYtMi44IDEuNy0zLjhDMTUuMSA1LjUgMTYuNiA1IDE4LjEgNWMxLjQgMCAyLjQuMiAzLjIuN1Y0LjVjLS43LS4zLTEuNy0uNS0zLjEtLjUtMy43IDAtNi45IDIuOS02LjkgNi40Ii8+PHBhdGggZD0iTTIxLjQgNy42VjYuNGMtLjktLjUtMS45LS43LTMuMi0uN3MtMi42LjUtMy42IDEuNC0xLjUgMi4xLTEuNSAzLjN2LjNjMCAyLjYgMi4xIDQuNyA0LjcgNC43IDIuMSAwIDIuOS0uNyAzLjItLjl2LTNoLTMuNHYxSDIwVjE0Yy0uMy4xLTEgLjQtMi4yLjQtMSAwLTEuOS0uNC0yLjYtMS4xcy0xLjEtMS42LTEuMS0yLjZ2LS4zYzAtMiAxLjktMy43IDQuMS0zLjcgMS41IDAgMi41LjIgMy4yLjkiLz48L2c+PGcgZmlsbD0ibm9uZSI+PHBhdGggZD0iTTAgMTAuNHYuM2MwIDEuOC43IDMuNCAxLjkgNC42czIuOCAxLjkgNC41IDEuOWMxLjQgMCAyLjYtLjMgMy43LS45LjktLjUgMS4yLTEgMS4zLTEuMVY5LjhINi4ydjFoNC4ydjQuMWMtLjUuNS0xLjYgMS4zLTMuOSAxLjMtMS41IDAtMi44LS42LTMuOS0xLjYtMS0xLTEuNi0yLjQtMS42LTMuOXYtLjNjMC0xLjQuNi0yLjggMS43LTMuOEMzLjggNS41IDUuMyA1IDYuOCA1YzEuNCAwIDIuNC4yIDMuMi43VjQuNUM5LjMgNC4yIDguMyA0IDYuOSA0IDMuMSA0IDAgNi45IDAgMTAuNCIvPjxwYXRoIGQ9Ik0xMC4xIDcuNlY2LjRjLS45LS41LTEuOS0uNy0zLjItLjdzLTIuNi41LTMuNiAxLjQtMS41IDIuMS0xLjUgMy4zdi4zYzAgMi42IDIuMSA0LjcgNC43IDQuNyAyLjEgMCAyLjktLjcgMy4yLS45di0zSDYuMnYxaDIuNVYxNGMtLjMuMS0xIC40LTIuMi40LTEgMC0xLjktLjQtMi42LTEuMXMtMS4xLTEuNi0xLjEtMi42di0uM2MwLTIgMS45LTMuNyA0LjEtMy43IDEuNSAwIDIuNC4yIDMuMi45Ii8+PC9nPjxnIGZpbGw9Im5vbmUiPjxwYXRoIGQ9Ik0yMi43IDEwLjR2LjNjMCAxLjguNyAzLjQgMS45IDQuNnMyLjggMS45IDQuNSAxLjljMS40IDAgMi42LS4zIDMuNy0uOS45LS41IDEuMi0xIDEuMy0xLjFWOS44aC01LjJ2MUgzM3Y0LjFjLS41LjUtMS42IDEuMy0zLjkgMS4zLTEuNSAwLTIuOC0uNi0zLjktMS42LTEtMS0xLjYtMi40LTEuNi0zLjl2LS4zYzAtMS40LjYtMi44IDEuNy0zLjhDMjYuNCA1LjUgMjcuOSA1IDI5LjQgNWMxLjQgMCAyLjQuMiAzLjIuN1Y0LjVjLS43LS4zLTEuNy0uNS0zLjEtLjUtMy43IDAtNi44IDIuOS02LjggNi40Ii8+PHBhdGggZD0iTTMyLjggNy42VjYuNGMtLjktLjUtMS45LS43LTMuMi0uN1MyNyA2LjIgMjYgNy4xcy0xLjUgMi4xLTEuNSAzLjN2LjNjMCAyLjYgMi4xIDQuNyA0LjcgNC43IDIuMSAwIDIuOS0uNyAzLjItLjl2LTNIMjl2MWgyLjVWMTRjLS4zLjEtMSAuNC0yLjIuNC0xIDAtMS45LS40LTIuNi0xLjFzLTEuMS0xLjYtMS4xLTIuNnYtLjNjMC0yIDEuOS0zLjcgNC4xLTMuNyAxLjQgMCAyLjMuMiAzLjEuOSIvPjwvZz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/payment-methods/alipay.svg
const alipay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cmVjdCB3aWR0aD0iNjQiIGhlaWdodD0iNDAiIGZpbGw9IiMwMEExRTkiIHJ4PSIzIi8+PHBhdGggZmlsbD0iI2ZmZiIgZD0iTTIxLjY1OCA2QzE5LjA4MyA2IDE3IDguMDA4IDE3IDEwLjQ4NnYxOS4wMjhDMTcgMzEuOTkxIDE5LjA4MyAzNCAyMS42NTggMzRINDEuNDJjMi41NzMgMCA0LjY1Ny0yLjAwOSA0LjY1Ny00LjQ4NnYtLjE5NGMtLjA4Ny0uMDM1LTcuNTU3LTMuMDM1LTExLjM1NC00Ljc5NC0yLjU2MiAzLjAzNi01Ljg2NSA0Ljg3OC05LjI5NiA0Ljg3OC01LjggMC03Ljc3LTQuODktNS4wMjQtOC4xMDcuNTk5LS43MDIgMS42MTgtMS4zNzIgMy4xOTktMS43NDcgMi40NzMtLjU4NiA2LjQxLjM2NSAxMC4xIDEuNTM3YTE5IDE5IDAgMCAwIDEuNjM3LTMuODU0SDIzLjk3di0xLjEwOWg1Ljg2M3YtMS45ODhoLTcuMXYtMS4xMWg3LjFWMTAuMTlzMC0uNDc4LjUwMy0uNDc4SDMzLjJ2My4zMTRoNy4wMnYxLjExSDMzLjJ2MS45ODhoNS43M2EyMiAyMiAwIDAgMS0yLjQyNiA1LjkwMmMxLjc0LjYwNiAzLjMgMS4xOCA0LjQ2MyAxLjU1NiAzLjg4MSAxLjI1IDQuOTY4IDEuNDAzIDUuMTA5IDEuNDE5VjEwLjQ4NkM0Ni4wNzcgOC4wMDkgNDMuOTkzIDYgNDEuNDIgNnptMy4xODggMTUuMTdxLS4zNzMuMDA0LS43NS4wNGMtLjcyNy4wNy0yLjA5LjM4LTIuODM3IDEuMDE0LTIuMjM0IDEuODc3LS44OTcgNS4zMDggMy42MjYgNS4zMDggMi42MyAwIDUuMjU3LTEuNjE4IDcuMzItNC4yMS0yLjY2LTEuMjUtNC45NTItMi4xNzgtNy4zNTktMi4xNTEiLz48L3N2Zz4=";
;// ../../packages/js/onboarding/src/images/payment-methods/wechatpay.svg
const wechatpay_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iNjQiIGhlaWdodD0iNDAiIHZpZXdCb3g9IjAgMCA2NCA0MCIgZmlsbD0ibm9uZSIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj48cmVjdCB3aWR0aD0iNjQiIGhlaWdodD0iNDAiIGZpbGw9IndoaXRlIi8+PHBhdGggZD0iTTI3LjEsMjQuMTJjLS4xNy4wOC0uMzUuMTItLjU0LjEyLS40MywwLS44My0uMjMtMS4wNC0uNjFsLS4wOC0uMTYtMy4yOS03LjAxYy0uMDMtLjA4LS4wNS0uMTYtLjA0LS4yNCwwLS4xNS4wNi0uMy4xNy0uNDEuMTEtLjExLjI2LS4xNy40Mi0uMTYuMTMsMCwuMjcuMDUuMzguMTJsMy44OCwyLjY5Yy4zLjE4LjY1LjI4LDEsLjI5LjIxLDAsLjQzLS4wNC42My0uMTJsMTguMTctNy45MWMtMy4zLTMuNzktOC42Ny02LjI0LTE0LjcxLTYuMjQtOS45NiwwLTE4LjAxLDYuNTYtMTguMDEsMTQuNjcsMCw0LjQsMi40Miw4LjQsNi4yMSwxMS4wOS40NC4yNy42Mi44My40MiwxLjMxLS4yOSwxLjEtLjc5LDIuOS0uNzksMi45Ny0uMDUuMTQtLjA4LjMtLjA4LjQ1LDAsLjE1LjA2LjMuMTcuNDEuMTEuMTEuMjYuMTcuNDIuMTYuMTIsMCwuMjQtLjA0LjMzLS4xMmwzLjkyLTIuMjRjLjI5LS4xNy42Mi0uMjcuOTYtLjI5LjE4LDAsLjM3LjAzLjU0LjA4LDEuOTEuNTUsMy44OS44Miw1Ljg4LjgyLDkuOTIsMCwxOC02LjU2LDE4LTE0LjY3LS4wMi0yLjQyLS43My00Ljc4LTIuMDQtNi44MWwtMjAuNzEsMTEuNzQtLjEzLjA4aDBaIiBmaWxsPSIjMWFhZDE5Ii8+PC9zdmc+";
;// ../../packages/js/onboarding/src/images/payment-methods/multibanco.svg
const multibanco_namespaceObject = "data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI2NCIgaGVpZ2h0PSI0MCIgZmlsbD0ibm9uZSIgdmlld0JveD0iMCAwIDY0IDQwIj48cmVjdCB3aWR0aD0iNjQiIGhlaWdodD0iNDAiIGZpbGw9IiNmZmYiIHJ4PSIzIi8+PHBhdGggZmlsbD0iIzNENzNCOSIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMTQuMDcgMjcuNWg2LjQ5OGMxLjQ4MiAwIDEuNDk4LTEuNTY2IDEuMzQ2LTIuMzM4LS4wODItLjUyLS45NzEtLjUxMi0xLjA3IDB2LjYwMmEuNS41IDAgMCAxLS41MDQuNTAySDcuODg2YS41MS41MSAwIDAgMS0uNTA0LS41MDJ2LS42MDJjLS4wOTgtLjUxMi0uOTg3LS41Mi0xLjA3IDAtLjE1MS43NzItLjEzNiAyLjMzOCAxLjM0NyAyLjMzOHptLTQuNTktMTVoMTAuMDE1Yy43MDQgMCAxLjI4LjYwNiAxLjI4IDEuMzQ2di42NDJhLjYyLjYyIDAgMCAxLTEuMjM3LjAwN3YtLjM1YS40MS40MSAwIDAgMC0uNDEyLS40MUg5LjA5YS40MTMuNDEzIDAgMCAwLS40MTIuNDF2LjM0M2MwIC45MDQtMS4xODEuODk4LTEuMTgxLjAydi0uNjYxYy4wMDMtLjc0LjU3OC0xLjM0NyAxLjI4Mi0xLjM0N3oiIGNsaXAtcnVsZT0iZXZlbm9kZCIvPjxwYXRoIGZpbGw9IiMxRDFEMUIiIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTIwLjUyMiAxOS44OWExLjk2IDEuOTYgMCAwIDEgMS4xNzIgMS43NjJjMCAxLjA4Mi0uOTUxIDEuOTY4LTIuMTE0IDEuOTY4aC0zLjI2M2EuNTQuNTQgMCAwIDEtLjU1NC0uNTExVjE2Ljk0YS41NC41NCAwIDAgMSAuNTQ1LS41NGgyLjcxNmEyLjA4IDIuMDggMCAwIDEgMS45MTMgMS4yNTIgMi4wNSAyLjA1IDAgMCAxLS40MTUgMi4yMzhtLTIuNDM0LS41MDJoMS4wMzV2LS4wMTFhMSAxIDAgMCAwIC41OTgtLjMzLjk4Ljk4IDAgMCAwIC4yMzktLjYzNy45OC45OCAwIDAgMC0uMjktLjY5MSAxIDEgMCAwIDAtLjY5NS0uMjg4aC0yLjA4NnY1LjExN2gyLjY0NGExLjAyNSAxLjAyNSAwIDAgMCAuOTctLjYxNiAxLjAwNiAxLjAwNiAwIDAgMC0uNTctMS4zMzcgMSAxIDAgMCAwLS40LS4wNjhoLTEuNDQ1YS41OC41OCAwIDAgMS0uNTI4LS4zNS41NjQuNTY0IDAgMCAxIC4zMDktLjc0My42LjYgMCAwIDEgLjIxOS0uMDQzIiBjbGlwLXJ1bGU9ImV2ZW5vZGQiLz48cGF0aCBmaWxsPSIjMUQxRDFCIiBkPSJNMTUuMjQ0IDIzLjAwNmEuNjQ1LjY0NSAwIDAgMS0uMzMuNjYxLjY1Ny42NTcgMCAwIDEtLjk3Mi0uNTI0bC0uNTM5LTQuOTAzLTEuODk2IDQuNzk0di4wNTlhLjYuNiAwIDAgMS0uMTY0LjE4NmwtLjAxLjAwOGEuNi42IDAgMCAxLS4xMTQuMDhsLS4wMTIuMDA2LS4wMTEuMDA2aC0uMDY1YS42LjYgMCAwIDEtLjE5Mi4wMzZoLS4wNDdhLjYuNiAwIDAgMS0uMjE1LS4wNDRoLS4wNTNsLS4wMTItLjAwNi0uMDEtLjAwNmgtLjAwNmEuNi42IDAgMCAxLS4xMDMtLjA2OWwtLjAyMi0uMDItLjAxNi0uMDE1LS4wNC0uMDEtLjAxOS0uMDIxYS42LjYgMCAwIDEtLjA2OS0uMTAzdi0uMDA2bC0uMDA2LS4wMS0uMDA2LS4wMTF2LS4wNDlMOC4zODMgMTguMjRsLS41MzcgNC45MDNhLjY1LjY1IDAgMCAxLS4yNC40MzcuNjYuNjYgMCAwIDEtLjkyLS4wOTcuNjUuNjUgMCAwIDEtLjE0LS40NzdsLjYzMi01Ljc4YTEuMDcgMS4wNyAwIDAgMSAuNDYtLjc2NyAxLjEgMS4xIDAgMCAxIC40NzUtLjE4M2guMDM1cS4wODItLjAwNi4xNjYgMGExLjA3IDEuMDcgMCAwIDEgLjY2LjI2Yy4xMzMuMTEzLjIzNS4yNTcuMy40MmwxLjYyIDQuMDcgMS42Mi00LjA4NGExLjA3IDEuMDcgMCAwIDEgLjk1OC0uNjhxLjA4NC0uMDA1LjE2NiAwaC4wMzVhMS4wOSAxLjA5IDAgMCAxIC44OTMuNzVxLjAzMS4xLjA0My4yMDV6bTE1LjYyOC00LjcwNGEuMzguMzggMCAwIDEgLjM4Ni0uMzgzLjM4Ny4zODcgMCAwIDEgLjM4Ny4zODN2Mi4wNzFhMS43MiAxLjcyIDAgMCAxLS41MDcgMS4yMTUgMS43NCAxLjc0IDAgMCAxLTEuMjIyLjUwNSAxLjc0IDEuNzQgMCAwIDEtMS4yMjMtLjUwNCAxLjcyIDEuNzIgMCAwIDEtLjUwOC0xLjIxM3YtMi4wNzJhLjM4LjM4IDAgMCAxIC4yMy0uMzguMzkuMzkgMCAwIDEgLjUyLjIyNS40LjQgMCAwIDEgLjAyLjE1NXYyLjA3MmEuOTYuOTYgMCAwIDAgLjI4NS42NzNjLjE4LjE3OC40MjQuMjguNjc4LjI4MWEuOTcuOTcgMCAwIDAgLjY4LS4yODIuOTYuOTYgMCAwIDAgLjI4MS0uNjc1em0zLjY1MyAzLjAyNmEuMzg3LjM4NyAwIDAgMSAuMzg2LjM4My4zOC4zOCAwIDAgMS0uMzg2LjM4NGgtMS4wNzJjLS4zODQgMC0uNzUyLS4xNTEtMS4wMjQtLjQyMWExLjQzIDEuNDMgMCAwIDEtLjQyMy0xLjAxNnYtMi4zNTZhLjM4LjM4IDAgMCAxIC4zODMtLjM4MS4zODUuMzg1IDAgMCAxIC4zODQuMzgxdjIuMzUxYS42ODQuNjg0IDAgMCAwIC42ODEuNjc3aDEuMDd6bS02LjQ5LjM0MWEuMzguMzggMCAwIDEtLjE4Ni40LjM4Ny4zODcgMCAwIDEtLjU4LS4zMWwtLjMyOS0yLjc2LTEuMTc4IDIuNzA4YS4zODUuMzg1IDAgMCAxLS43MDcgMGwtMS4xNzktMi43MDgtLjMzMSAyLjc2YS4zOC4zOCAwIDAgMS0uMjc2LjM0NS4zOS4zOSAwIDAgMS0uNDItLjE0LjM4LjM4IDAgMCAxLS4wNy0uMjk1bC4zODktMy4yMDRhLjYxLjYxIDAgMCAxIC4zMzgtLjQ3NmwuMDc1LS4wMzRoLjAzYS42Ni42NiAwIDAgMSAuNzMuMjMyLjYuNiAwIDAgMSAuMDY3LjExNWwxIDIuMzAyLjk5OS0yLjMyYS42My42MyAwIDAgMSAuNDU0LS4zNjMgMSAxIDAgMCAxIC4xMTMtLjAxNmguMTE5YS42NS42NSAwIDAgMSAuNTMzLjQxNXEuMDE1LjAzNy4wMi4wNzV2LjA1em04LjE3MS4wNDJhLjM4LjM4IDAgMCAxLS4zODcuMzg0LjM5LjM5IDAgMCAxLS4zODYtLjM4NHYtMy4wMjVoLTEuMDk3YS4zODcuMzg3IDAgMCAxLS4zODYtLjM4NC4zOC4zOCAwIDAgMSAuMzg2LS4zODNoMi45NjdhLjM5LjM5IDAgMCAxIC4zODYuMzgzLjM4LjM4IDAgMCAxLS4zODYuMzg0aC0xLjA5N3ptMi40MDcgMGEuMzguMzggMCAwIDEtLjM4Ni4zODQuMzkuMzkgMCAwIDEtLjM4Ni0uMzg0di0zLjQwOWEuMzguMzggMCAwIDEgLjM4Ni0uMzgzLjM4Ny4zODcgMCAwIDEgLjM4Ni4zODN6bTcuOTA3LS4wNDJhLjM4LjM4IDAgMCAxLS4zMzkuNDA2LjM5LjM5IDAgMCAxLS40MjYtLjMxNGwtLjEzNy0xLjA4M2gtMS4zMjZhLjM5LjM5IDAgMCAxLS4zODQtLjIyOS4zOC4zOCAwIDAgMSAuMjI3LS41MTYuNC40IDAgMCAxIC4xNTctLjAyaDEuMjRsLS4wMzYtLjI4MnYtLjAyN2ExLjMgMS4zIDAgMCAwLS4xMjMtLjM5Ny44Ny44NyAwIDAgMC0uOTc3LS40OTQuOC44IDAgMCAwLS4xNzIuMDY1IDEuMDggMS4wOCAwIDAgMC0uNTM2Ljg1M2wtLjI0MSAyLjEzYS4zOC4zOCAwIDAgMS0uMjc1LjMyNS4zOS4zOSAwIDAgMS0uNDA2LS4xMjguMzguMzggMCAwIDEtLjA4Mi0uMjhsLjI0LTIuMTNhMS44MiAxLjgyIDAgMCAxIC45NTItMS40NTMgMS42IDEuNiAwIDAgMSAxLjU4OC4wOWMuMjYuMTY3LjQ2Ni40MDQuNTk1LjY4NHEuMDguMTU3LjEzMi4zMjUuMDQ0LjE1NC4wNjYuMzEzYS4xLjEgMCAwIDEgMCAuMDM0em0xLjE3OS4wNDJhLjM4LjM4IDAgMCAxLS4yMy4zODEuMzg4LjM4OCAwIDAgMS0uNTQtLjM4di0zLjE2YS4zLjMgMCAwIDEgMC0uMDY1LjYuNiAwIDAgMSAuMDMtLjEyNGwuMDMxLS4wNjhhLjU1LjU1IDAgMCAxIC4zMDItLjI1bC4wNTMtLjAxNGguMTQzYS41NS41NSAwIDAgMSAuNDA2LjIwOGwyLjA0NSAyLjYwMXYtMi41MzhhLjM4LjM4IDAgMCAxIC4zODYtLjM4My4zOS4zOSAwIDAgMSAuMzg2LjM4M3YzLjE1OWEuNTQuNTQgMCAwIDEtLjMzLjQ5NGwtLjAzMS4wMTRhLjU1LjU1IDAgMCAxLS40MTQtLjAyM2wtLjA1LS4wMjVhLjUuNSAwIDAgMS0uMDc1LS4wNTlsLS4wNS0uMDUtLjAxMy0uMDE1LTIuMDUtMi42MXptNi4wMjQtLjM4M2EuMzg3LjM4NyAwIDAgMSAuMzg2LjM4My4zOC4zOCAwIDAgMS0uMzg2LjM4NGgtMS4xMzZjLS40MDMgMC0uNzktLjE2LTEuMDc1LS40NDJhMS41IDEuNSAwIDAgMS0uNDQ0LTEuMDY3di0xLjE1M2MwLS40LjE2MS0uNzg0LjQ0Ni0xLjA2NmExLjUzIDEuNTMgMCAwIDEgMS4wNzMtLjQ0NGgxLjEzNmEuMzg3LjM4NyAwIDAgMSAuMzg2LjM4NC4zOC4zOCAwIDAgMS0uMzg2LjM4M2gtMS4xMzZhLjc2Ljc2IDAgMCAwLS41MzIuMjI2Ljc0Ljc0IDAgMCAwLS4yMjcuNTI2djEuMTUzYS43NS43NSAwIDAgMCAuMjIyLjUyNi43Ni43NiAwIDAgMCAuNTMuMjJoMS4xMzZ6bTIuMjMzLTIuNjQ1YTEuMDUgMS4wNSAwIDAgMC0uNzMuMjkuOTQuOTQgMCAwIDAtLjI5Ny42NzZ2LjcxNWEuOTMuOTMgMCAwIDAgLjI5NS42NzdjLjE5Ny4xODYuNDU4LjI5LjczLjI4OS4yNy4wMDEuNTMyLS4xMDIuNzI4LS4yODlhLjk0Ljk0IDAgMCAwIC4yOTgtLjY3N3YtLjcxNWEuOTQuOTQgMCAwIDAtLjI5NS0uNjc3IDEuMDcgMS4wNyAwIDAgMC0uNzMyLS4yODltMC0uNzY0Yy40Ny0uMDAyLjkyMy4xNzcgMS4yNjMuNWExLjcgMS43IDAgMCAxIC41MzQgMS4yMjh2LjcxNWExLjcgMS43IDAgMCAxLS41MzQgMS4yMjdjLS4zNC4zMjQtLjc5Mi41MDMtMS4yNjMuNTAxYTEuODIgMS44MiAwIDAgMS0xLjI2My0uNSAxLjcgMS43IDAgMCAxLS41MzEtMS4yMjh2LS43MTVhMS43IDEuNyAwIDAgMSAuNTMxLTEuMjI3IDEuODIgMS44MiAwIDAgMSAxLjI2My0uNTAxbS0xNi4yNDcuNzY3djIuNjQyaDEuNDlhLjQ5LjQ5IDAgMCAwIC40NDgtLjI5OS40OC40OCAwIDAgMC0uMDkyLS41MDlsLS4wMTYtLjAxNGEuNDguNDggMCAwIDAtLjM0LS4xNDRoLS41MTRhLjM5LjM5IDAgMCAxLS4zODYtLjM4My4zOC4zOCAwIDAgMSAuMzg2LS4zODRoLjE3NWEuNDguNDggMCAwIDAgLjM5Mi0uMjguNDUuNDUgMCAwIDAtLjA5OC0uNDk1LjQ2LjQ2IDAgMCAwLS4zMi0uMTMyaC0xLjEyNXptLS43NzMgMS4yOTd2LTEuNjY1cTAtLjA4LjAzMi0uMTUxYS41LjUgMCAwIDEgLjA4OS0uMTMzLjQuNCAwIDAgMSAuMjU0LS4xMDloMS41MWMuMzI3IDAgLjY0LjEyOS44Ny4zNThhMS4yMiAxLjIyIDAgMCAxIC4xNzEgMS41MTNxLjEyMy4wNzMuMjI3LjE3MWwuMDI1LjAyN2ExLjIzNiAxLjIzNiAwIDAgMS0uMDI1IDEuNzM2IDEuMjYgMS4yNiAwIDAgMS0uODg2LjM2NWgtMS44OGEuMzg3LjM4NyAwIDAgMS0uMzg2LS4zODR6Ii8+PC9zdmc+";
;// ../../packages/js/onboarding/src/components/WooPaymentsMethodsLogos/index.tsx
/* unused harmony import specifier */ var useState;
/* unused harmony import specifier */ var useRef;
/* unused harmony import specifier */ var useEffect;
/* unused harmony import specifier */ var Popover;
/* unused harmony import specifier */ var visa;
/* unused harmony import specifier */ var mastercard;
/* unused harmony import specifier */ var amex;
/* unused harmony import specifier */ var discover;
/* unused harmony import specifier */ var applepay;
/* unused harmony import specifier */ var googlepay;
/* unused harmony import specifier */ var jcb;
/* unused harmony import specifier */ var cartebancaire;
/* unused harmony import specifier */ var unionpay;
/* unused harmony import specifier */ var diners;
/* unused harmony import specifier */ var eftpos;
/* unused harmony import specifier */ var woopay;
/* unused harmony import specifier */ var afterpay;
/* unused harmony import specifier */ var affirm;
/* unused harmony import specifier */ var klarna;
/* unused harmony import specifier */ var ideal;
/* unused harmony import specifier */ var bancontact;
/* unused harmony import specifier */ var eps;
/* unused harmony import specifier */ var becs;
/* unused harmony import specifier */ var przelewy24;
/* unused harmony import specifier */ var grabpay;
/* unused harmony import specifier */ var alipay;
/* unused harmony import specifier */ var wechatpay;
/* unused harmony import specifier */ var multibanco;
/* unused harmony import specifier */ var WooPaymentsMethodsLogos_jsx;
/* unused harmony import specifier */ var WooPaymentsMethodsLogos_jsxs;
/**
 * External dependencies
 */



/**
 * Internal dependencies
 */

























/**
 * Payment methods list.
 */
const PaymentMethods = (/* unused pure expression or super */ null && ([{
  name: 'visa',
  src: visa
}, {
  name: 'mastercard',
  src: mastercard
}, {
  name: 'amex',
  src: amex,
  background: '#006FCF'
}, {
  name: 'discover',
  src: discover
}, {
  name: 'woopay',
  src: woopay,
  background: '#873EFF'
}, {
  name: 'applepay',
  src: applepay
}, {
  name: 'googlepay',
  src: googlepay
}, {
  name: 'afterpay',
  src: afterpay,
  background: '#B2FCE4'
}, {
  name: 'affirm',
  src: affirm
}, {
  name: 'klarna',
  src: klarna,
  background: '#FFA8CD'
}, {
  name: 'cartebancaire',
  src: cartebancaire,
  background: 'linear-gradient(30deg, #2E2E79 0%, #2581C4 25%, #E6D6DB 50%, #E3756A 75%, #C90C0F 100%)'
}, {
  name: 'unionpay',
  src: unionpay
}, {
  name: 'diners',
  src: diners
}, {
  name: 'eftpos',
  src: eftpos,
  background: 'rgba(31, 0, 56, 1)'
}, {
  name: 'jcb',
  src: jcb,
  background: 'rgba(14, 76, 150, 1)'
}, {
  name: 'bancontact',
  src: bancontact
}, {
  name: 'becs',
  src: becs
}, {
  name: 'eps',
  src: eps
}, {
  name: 'ideal',
  src: ideal
}, {
  name: 'przelewy24',
  src: przelewy24
}, {
  name: 'grabpay',
  src: grabpay
}, {
  name: 'alipay',
  src: alipay
}, {
  name: 'wechatpay',
  src: wechatpay
}, {
  name: 'multibanco',
  src: multibanco
}]));

// Logos are decorative: the surrounding copy and the "+N" affordance convey
// the meaning, so they carry no accessible name (matching the prior inline SVGs).
const renderLogo = pm => /*#__PURE__*/WooPaymentsMethodsLogos_jsx("img", {
  src: pm.src,
  alt: "",
  width: pm.background ? 40 : 38,
  height: pm.background ? 26 : 24,
  className: pm.background ? 'has-background' : undefined,
  style: pm.background ? {
    background: pm.background
  } : undefined,
  loading: "lazy"
}, pm.name);
const WooPaymentsMethodsLogos = ({
  /**
   * Whether the store (location) is eligible for WooPay.
   * Based on this we will include or not the WooPay logo in the list.
   */
  isWooPayEligible = false,
  /**
   * Maximum number of logos to be displayed (on a desktop screen).
   */
  maxElements = 10,
  /**
   * Breakpoint at which the number of logos to display changes to the tablet layout.
   */
  tabletWidthBreakpoint = 768,
  /**
   * Maximum number of logos to be displayed on a tablet screen.
   */
  maxElementsTablet = 7,
  /**
   * Breakpoint at which the number of logos to display changes to the mobile layout.
   */
  mobileWidthBreakpoint = 480,
  /**
   * Maximum number of logos to be displayed on a mobile screen.
   */
  maxElementsMobile = 5,
  /**
   * Total number of payment methods that WooPayments supports.
   * Defaults to the number of logos in the list, so adding a logo keeps the "+N" count in sync.
   * If not eligible for WooPay, the total number of payment methods is reduced by one.
   */
  totalPaymentMethods = PaymentMethods.length
}) => {
  const [maxShownElements, setMaxShownElements] = useState(maxElements);
  const [isPopoverVisible, setPopoverVisible] = useState(false);
  const buttonRef = useRef(null);
  const handleClick = event => {
    const clickedElement = event.target;
    const parentDiv = clickedElement.closest('.woocommerce-woopayments-payment-methods-logos-count');
    if (buttonRef.current && parentDiv !== buttonRef.current) {
      return;
    }
    setPopoverVisible(prev => !prev);
  };
  const handleFocusOutside = () => {
    setPopoverVisible(false);
  };
  const handleKeyDown = event => {
    if (event.key === 'Escape' && isPopoverVisible) {
      event.stopPropagation();
      setPopoverVisible(false);
      buttonRef.current?.focus();
    } else if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      handleClick(event);
    }
  };

  // Handle Escape key globally when popover is open (for portal focus)
  useEffect(() => {
    if (!isPopoverVisible) {
      return;
    }
    const handleGlobalKeyDown = event => {
      if (event.key === 'Escape') {
        event.stopPropagation();
        setPopoverVisible(false);
        buttonRef.current?.focus();
      }
    };
    document.addEventListener('keydown', handleGlobalKeyDown);
    return () => {
      document.removeEventListener('keydown', handleGlobalKeyDown);
    };
  }, [isPopoverVisible]);

  // Reduce the total number of payment methods by one if the store is not eligible for WooPay.
  const maxSupportedPaymentMethods = isWooPayEligible ? totalPaymentMethods : totalPaymentMethods - 1;

  /**
   * Determine the maximum number of logos to display, taking into account WooPay’s eligibility.
   */
  const getMaxShownElements = maxElementsNumber => {
    if (!isWooPayEligible) {
      return maxElementsNumber + 1;
    }
    return maxElementsNumber;
  };
  useEffect(() => {
    const updateMaxElements = () => {
      if (window.innerWidth <= mobileWidthBreakpoint) {
        setMaxShownElements(maxElementsMobile);
      } else if (window.innerWidth <= tabletWidthBreakpoint) {
        setMaxShownElements(maxElementsTablet);
      } else {
        setMaxShownElements(maxElements);
      }
    };
    updateMaxElements();

    // Update the number of logos to display when the window is resized.
    window.addEventListener('resize', updateMaxElements);

    // Cleanup on unmount.
    return () => {
      window.removeEventListener('resize', updateMaxElements);
    };
  }, [maxElements, maxElementsMobile, maxElementsTablet, tabletWidthBreakpoint, mobileWidthBreakpoint]);
  const visiblePaymentMethods = PaymentMethods.slice(0, getMaxShownElements(maxShownElements)).filter(pm => isWooPayEligible || pm.name !== 'woopay');
  const hiddenPaymentMethods = PaymentMethods.slice(getMaxShownElements(maxShownElements)).filter(pm => isWooPayEligible || pm.name !== 'woopay');
  return /*#__PURE__*/WooPaymentsMethodsLogos_jsxs("div", {
    className: "woocommerce-woopayments-payment-methods-logos",
    children: [visiblePaymentMethods.map(renderLogo), maxShownElements < maxSupportedPaymentMethods && /*#__PURE__*/WooPaymentsMethodsLogos_jsxs("div", {
      className: "woocommerce-woopayments-payment-methods-logos-count",
      role: "button",
      tabIndex: 0,
      ref: buttonRef,
      onClick: handleClick,
      onKeyDown: handleKeyDown,
      children: ["+ ", maxSupportedPaymentMethods - maxShownElements, isPopoverVisible && /*#__PURE__*/WooPaymentsMethodsLogos_jsx(Popover, {
        className: "woocommerce-woopayments-payment-methods-logos-popover",
        placement: "top-start",
        offset: 4,
        variant: "unstyled",
        focusOnMount: true,
        noArrow: true,
        shift: true,
        onFocusOutside: handleFocusOutside,
        onKeyDown: handleKeyDown,
        children: /*#__PURE__*/WooPaymentsMethodsLogos_jsx("div", {
          className: "woocommerce-woopayments-payment-methods-logos",
          children: hiddenPaymentMethods.map(renderLogo)
        })
      })]
    })]
  });
};
try {
    // @ts-ignore
    WooPaymentsMethodsLogos.displayName = "WooPaymentsMethodsLogos";
    // @ts-ignore
    WooPaymentsMethodsLogos.__docgenInfo = { "description": "", "displayName": "WooPaymentsMethodsLogos", "props": { "isWooPayEligible": { "defaultValue": { value: "false" }, "description": "", "name": "isWooPayEligible", "required": false, "type": { "name": "boolean" } }, "maxElements": { "defaultValue": { value: "10" }, "description": "", "name": "maxElements", "required": false, "type": { "name": "number" } }, "tabletWidthBreakpoint": { "defaultValue": { value: "768" }, "description": "", "name": "tabletWidthBreakpoint", "required": false, "type": { "name": "number" } }, "maxElementsTablet": { "defaultValue": { value: "7" }, "description": "", "name": "maxElementsTablet", "required": false, "type": { "name": "number" } }, "mobileWidthBreakpoint": { "defaultValue": { value: "480" }, "description": "", "name": "mobileWidthBreakpoint", "required": false, "type": { "name": "number" } }, "maxElementsMobile": { "defaultValue": { value: "5" }, "description": "", "name": "maxElementsMobile", "required": false, "type": { "name": "number" } }, "totalPaymentMethods": { "defaultValue": { value: "PaymentMethods.length" }, "description": "", "name": "totalPaymentMethods", "required": false, "type": { "name": "number" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooPaymentsMethodsLogos/index.tsx#WooPaymentsMethodsLogos"] = { docgenInfo: WooPaymentsMethodsLogos.__docgenInfo, name: "WooPaymentsMethodsLogos", path: "../../packages/js/onboarding/src/components/WooPaymentsMethodsLogos/index.tsx#WooPaymentsMethodsLogos" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx
/* unused harmony import specifier */ var createInterpolateElement;
/* unused harmony import specifier */ var __;
/* unused harmony import specifier */ var CardFooter;
/* unused harmony import specifier */ var CardBody;
/* unused harmony import specifier */ var Card;
/* unused harmony import specifier */ var Text;
/* unused harmony import specifier */ var WCPayBanner_WooPaymentsMethodsLogos;
/* unused harmony import specifier */ var WCPayBanner_WCPayBannerImage;
/* unused harmony import specifier */ var WCPayBanner_jsxs;
/* unused harmony import specifier */ var WCPayBanner_jsx;
/* unused harmony import specifier */ var _Fragment;
/**
 * External dependencies
 */





/**
 * Internal dependencies
 */



const WCPayBannerFooter = ({
  isWooPayEligible
}) => /*#__PURE__*/WCPayBanner_jsxs(CardFooter, {
  className: "woocommerce-recommended-payments-banner__footer",
  children: [/*#__PURE__*/WCPayBanner_jsx("div", {
    children: /*#__PURE__*/WCPayBanner_jsx(Text, {
      variant: "caption",
      as: "p",
      size: "12",
      lineHeight: "16px",
      children: __('WooPayments is pre-integrated with popular payment options:', 'woocommerce')
    })
  }), /*#__PURE__*/WCPayBanner_jsx(WCPayBanner_WooPaymentsMethodsLogos, {
    isWooPayEligible: isWooPayEligible,
    maxElements: 10
  })]
});
const WCPayBannerText = ({
  actionButton
}) => {
  return /*#__PURE__*/WCPayBanner_jsxs("div", {
    className: "woocommerce-recommended-payments-banner__text_container",
    children: [/*#__PURE__*/WCPayBanner_jsx(Text, {
      className: "woocommerce-recommended-payments__header-title",
      variant: "title.small",
      as: "p",
      size: "24",
      lineHeight: "28px",
      padding: "0 20px 0 0",
      children: createInterpolateElement(__('Payments made simple, designed exclusively<br/>for WooCommerce stores.', 'woocommerce'), {
        br: /*#__PURE__*/WCPayBanner_jsx("br", {})
      })
    }), actionButton]
  });
};
const WCPayBannerBody = ({
  actionButton,
  textPosition,
  bannerImage = /*#__PURE__*/WCPayBanner_jsx(WCPayBanner_WCPayBannerImage, {}),
  isWooPayEligible
}) => {
  return /*#__PURE__*/WCPayBanner_jsx(CardBody, {
    className: "woocommerce-recommended-payments-banner__body",
    children: textPosition === 'left' ? /*#__PURE__*/WCPayBanner_jsxs(_Fragment, {
      children: [/*#__PURE__*/WCPayBanner_jsx(WCPayBannerText, {
        actionButton: actionButton,
        isWooPayEligible: isWooPayEligible
      }), /*#__PURE__*/WCPayBanner_jsx("div", {
        className: "woocommerce-recommended-payments-banner__image_container",
        children: bannerImage
      })]
    }) : /*#__PURE__*/WCPayBanner_jsxs(_Fragment, {
      children: [/*#__PURE__*/WCPayBanner_jsx("div", {
        className: "woocommerce-recommended-payments-banner__image_container",
        children: bannerImage
      }), /*#__PURE__*/WCPayBanner_jsx(WCPayBannerText, {
        actionButton: actionButton,
        isWooPayEligible: isWooPayEligible
      })]
    })
  });
};
const WCPayBanner = ({
  children
}) => {
  return /*#__PURE__*/WCPayBanner_jsx(Card, {
    size: "medium",
    className: "woocommerce-recommended-payments-banner",
    children: children
  });
};
try {
    // @ts-ignore
    WCPayBannerFooter.displayName = "WCPayBannerFooter";
    // @ts-ignore
    WCPayBannerFooter.__docgenInfo = { "description": "", "displayName": "WCPayBannerFooter", "props": { "isWooPayEligible": { "defaultValue": null, "description": "", "name": "isWooPayEligible", "required": true, "type": { "name": "boolean" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBannerFooter"] = { docgenInfo: WCPayBannerFooter.__docgenInfo, name: "WCPayBannerFooter", path: "../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBannerFooter" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    WCPayBannerText.displayName = "WCPayBannerText";
    // @ts-ignore
    WCPayBannerText.__docgenInfo = { "description": "", "displayName": "WCPayBannerText", "props": { "actionButton": { "defaultValue": null, "description": "", "name": "actionButton", "required": true, "type": { "name": "ReactNode" } }, "isWooPayEligible": { "defaultValue": null, "description": "", "name": "isWooPayEligible", "required": true, "type": { "name": "boolean" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBannerText"] = { docgenInfo: WCPayBannerText.__docgenInfo, name: "WCPayBannerText", path: "../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBannerText" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    WCPayBannerBody.displayName = "WCPayBannerBody";
    // @ts-ignore
    WCPayBannerBody.__docgenInfo = { "description": "", "displayName": "WCPayBannerBody", "props": { "textPosition": { "defaultValue": null, "description": "", "name": "textPosition", "required": true, "type": { "name": "enum", "value": [{ "value": "\"left\"" }, { "value": "\"right\"" }] } }, "actionButton": { "defaultValue": null, "description": "", "name": "actionButton", "required": true, "type": { "name": "ReactNode" } }, "bannerImage": { "defaultValue": { value: "<WCPayBannerImage />" }, "description": "", "name": "bannerImage", "required": false, "type": { "name": "ReactNode" } }, "isWooPayEligible": { "defaultValue": null, "description": "", "name": "isWooPayEligible", "required": true, "type": { "name": "boolean" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBannerBody"] = { docgenInfo: WCPayBannerBody.__docgenInfo, name: "WCPayBannerBody", path: "../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBannerBody" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    WCPayBanner.displayName = "WCPayBanner";
    // @ts-ignore
    WCPayBanner.__docgenInfo = { "description": "", "displayName": "WCPayBanner", "props": {} };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBanner"] = { docgenInfo: WCPayBanner.__docgenInfo, name: "WCPayBanner", path: "../../packages/js/onboarding/src/components/WCPayBanner/WCPayBanner.tsx#WCPayBanner" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WCPayBanner/index.ts



;// ../../packages/js/onboarding/src/components/WCPayBenefits/icons/payment-card.js
/**
 * External dependencies
 */


const PaymentCardIcon = () => /*#__PURE__*/(0,jsx_runtime.jsxs)("svg", {
  width: "24",
  height: "24",
  viewBox: "0 0 24 24",
  fill: "none",
  xmlns: "http://www.w3.org/2000/svg",
  children: [/*#__PURE__*/(0,jsx_runtime.jsx)("mask", {
    id: "mask0_5908_1374",
    style: {
      maskType: 'luminance'
    },
    maskUnits: "userSpaceOnUse",
    x: "2",
    y: "4",
    width: "20",
    height: "16",
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("path", {
      fillRule: "evenodd",
      clipRule: "evenodd",
      d: "M20 4H4C2.895 4 2 4.895 2 6V18C2 19.105 2.895 20 4 20H20C21.105 20 22 19.105 22 18V6C22 4.895 21.105 4 20 4ZM20 6V8H4V6H20ZM4 12V18H20V12H4ZM6 14H13V16H6V14ZM18 14H15V16H18V14Z",
      fill: "white"
    })
  }), /*#__PURE__*/(0,jsx_runtime.jsx)("g", {
    mask: "url(#mask0_5908_1374)",
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("rect", {
      width: "24",
      height: "24",
      fill: "#720EEC"
    })
  })]
});
;
PaymentCardIcon.__docgenInfo = {
  "description": "",
  "methods": [],
  "displayName": "PaymentCardIcon"
};
;// ../../packages/js/onboarding/src/components/WCPayBenefits/icons/International-market.js
/**
 * External dependencies
 */


const InternationalMarketIcon = () => /*#__PURE__*/(0,jsx_runtime.jsxs)("svg", {
  width: "25",
  height: "24",
  viewBox: "0 0 25 24",
  fill: "none",
  xmlns: "http://www.w3.org/2000/svg",
  children: [/*#__PURE__*/(0,jsx_runtime.jsx)("mask", {
    id: "mask0_5908_1702",
    style: {
      maskType: 'luminance'
    },
    maskUnits: "userSpaceOnUse",
    x: "2",
    y: "2",
    width: "21",
    height: "20",
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("path", {
      fillRule: "evenodd",
      clipRule: "evenodd",
      d: "M1.99991 12C1.99991 6.477 6.47691 2 11.9999 2C17.5229 2 21.9999 6.477 21.9999 12C21.9999 17.523 17.5229 22 11.9999 22C6.47691 22 1.99991 17.523 1.99991 12ZM14.9999 17L13.9999 18L11.9999 20C15.2389 20 18.0289 18.061 19.2859 15.286L18.9999 15H16.9999L15.9999 14V12L17.9999 10H19.7359C19.4339 8.834 18.8819 7.767 18.1299 6.87L14.9999 10L13.9999 9V7L14.9999 6V4.589C14.0729 4.212 13.0609 4 11.9999 4C10.9389 4 9.92691 4.212 8.99991 4.589V5L9.99991 6H11.9999V8L8.99991 11H6.99991V13H4.99991L3.99991 12C3.99991 16.072 7.05991 19.436 10.9999 19.931V18L8.99991 16V13H11.9999L12.9999 14V15H14.9999V17Z",
      fill: "white"
    })
  }), /*#__PURE__*/(0,jsx_runtime.jsx)("g", {
    mask: "url(#mask0_5908_1702)",
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("rect", {
      x: "-9.15527e-05",
      width: "24",
      height: "24",
      fill: "#720EEC"
    })
  })]
});
;
InternationalMarketIcon.__docgenInfo = {
  "description": "",
  "methods": [],
  "displayName": "InternationalMarketIcon"
};
;// ../../packages/js/onboarding/src/components/WCPayBenefits/icons/earn-manage.js
/**
 * External dependencies
 */


const EarnManageIcon = () => /*#__PURE__*/(0,jsx_runtime.jsxs)("svg", {
  width: "25",
  height: "24",
  viewBox: "0 0 25 24",
  fill: "none",
  xmlns: "http://www.w3.org/2000/svg",
  children: [/*#__PURE__*/(0,jsx_runtime.jsx)("mask", {
    id: "mask0_5908_1139",
    style: {
      maskType: 'luminance'
    },
    maskUnits: "userSpaceOnUse",
    x: "3",
    y: "2",
    width: "19",
    height: "19",
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("path", {
      fillRule: "evenodd",
      clipRule: "evenodd",
      d: "M20.9999 6V19C20.9999 20.104 20.1039 21 18.9999 21H4.99991C3.89591 21 2.99991 20.104 2.99991 19V6C2.99991 4.896 3.89591 4 4.99991 4H5.99991V2H7.99991V4H15.9999V2H17.9999V4H18.9999C20.1039 4 20.9999 4.896 20.9999 6ZM10.4979 18.001L6.79291 14.296L8.20791 12.881L10.5019 15.175L15.7949 9.882L17.2099 11.297L10.4979 18.001ZM4.99991 8H18.9999V19H4.99991V8Z",
      fill: "white"
    })
  }), /*#__PURE__*/(0,jsx_runtime.jsx)("g", {
    mask: "url(#mask0_5908_1139)",
    children: /*#__PURE__*/(0,jsx_runtime.jsx)("rect", {
      x: "-9.15527e-05",
      width: "24",
      height: "24",
      fill: "#720EEC"
    })
  })]
});
;
EarnManageIcon.__docgenInfo = {
  "description": "",
  "methods": [],
  "displayName": "EarnManageIcon"
};
;// ../../packages/js/onboarding/src/components/WCPayBenefits/icons/woopay.js
/**
 * External dependencies
 */


const WooPayIcon = () => /*#__PURE__*/(0,jsx_runtime.jsx)("svg", {
  width: "24",
  height: "24",
  viewBox: "0 0 24 13",
  fill: "none",
  xmlns: "http://www.w3.org/2000/svg",
  children: /*#__PURE__*/(0,jsx_runtime.jsx)("path", {
    d: "M6.53076 12.9364C8.02509 12.9364 9.22424 12.2203 10.1282 10.5731L12.1391 6.9207V10.0181C12.1391 11.8443 13.3567 12.9364 15.2384 12.9364C16.7143 12.9364 17.8028 12.3098 18.8543 10.5731L23.4849 2.98183C24.4996 1.31676 23.7801 0.0634766 21.5478 0.0634766C20.3487 0.0634766 19.5738 0.43946 18.8728 1.71064L15.6812 7.52944V2.35519C15.6812 0.815444 14.9248 0.0634766 13.5227 0.0634766C12.4158 0.0634766 11.5303 0.52898 10.8477 1.81807L7.8406 7.52944V2.4089C7.8406 0.761732 7.13956 0.0634766 5.4423 0.0634766H1.97399C0.664145 0.0634766 0 0.654308 0 1.74645C0 2.83859 0.701042 3.46523 1.97399 3.46523H3.39452V10.0002C3.39452 11.8443 4.66746 12.9364 6.53076 12.9364Z",
    fill: "#873EFF"
  })
});
;
WooPayIcon.__docgenInfo = {
  "description": "",
  "methods": [],
  "displayName": "WooPayIcon"
};
;// ../../packages/js/onboarding/src/components/WCPayBenefits/icons/index.ts




;// ../../packages/js/onboarding/src/components/WCPayBenefits/WCPayBenefits.tsx
/* unused harmony import specifier */ var WCPayBenefits_;
/* unused harmony import specifier */ var WCPayBenefits_Text;
/* unused harmony import specifier */ var Flex;
/* unused harmony import specifier */ var WCPayBenefits_PaymentCardIcon;
/* unused harmony import specifier */ var WCPayBenefits_InternationalMarketIcon;
/* unused harmony import specifier */ var WCPayBenefits_EarnManageIcon;
/* unused harmony import specifier */ var WCPayBenefits_WooPayIcon;
/* unused harmony import specifier */ var WCPayBenefits_jsxs;
/* unused harmony import specifier */ var WCPayBenefits_jsx;
/**
 * External dependencies
 */





/**
 * Internal dependencies
 */


const WCPayBenefits = ({
  isWooPayEligible = false
}) => {
  return /*#__PURE__*/WCPayBenefits_jsxs(Flex, {
    className: "woocommerce-wcpay-benefits",
    align: "top",
    children: [/*#__PURE__*/WCPayBenefits_jsxs(Flex, {
      className: "woocommerce-wcpay-benefits-benefit",
      children: [/*#__PURE__*/WCPayBenefits_jsx(Flex, {
        className: "woocommerce-wcpay-benefits-benefit-icon-container",
        children: /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_PaymentCardIcon, {})
      }), /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_Text, {
        as: "p",
        children: WCPayBenefits_('Offer your customers card payments, iDeal, and the ability to sell in-person with Woo mobile app.', 'woocommerce')
      })]
    }), /*#__PURE__*/WCPayBenefits_jsxs(Flex, {
      className: "woocommerce-wcpay-benefits-benefit",
      children: [/*#__PURE__*/WCPayBenefits_jsx(Flex, {
        className: "woocommerce-wcpay-benefits-benefit-icon-container",
        children: /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_InternationalMarketIcon, {})
      }), /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_Text, {
        as: "p",
        children: WCPayBenefits_('Sell to international markets and accept more than 135 currencies with local payment methods.', 'woocommerce')
      })]
    }), /*#__PURE__*/WCPayBenefits_jsxs(Flex, {
      className: "woocommerce-wcpay-benefits-benefit",
      children: [/*#__PURE__*/WCPayBenefits_jsx(Flex, {
        className: "woocommerce-wcpay-benefits-benefit-icon-container",
        children: /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_EarnManageIcon, {})
      }), /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_Text, {
        as: "p",
        children: WCPayBenefits_('Earn and manage recurring revenue and get automatic deposits into your nominated bank account.', 'woocommerce')
      })]
    }), isWooPayEligible && /*#__PURE__*/WCPayBenefits_jsxs(Flex, {
      className: "woocommerce-wcpay-benefits-benefit",
      children: [/*#__PURE__*/WCPayBenefits_jsx(Flex, {
        className: "woocommerce-wcpay-benefits-benefit-icon-container",
        children: /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_WooPayIcon, {})
      }), /*#__PURE__*/WCPayBenefits_jsx(WCPayBenefits_Text, {
        as: "p",
        children: WCPayBenefits_('Boost conversions with WooPay, a new express checkout feature included in WooPayments.', 'woocommerce')
      })]
    })]
  });
};
try {
    // @ts-ignore
    WCPayBenefits.displayName = "WCPayBenefits";
    // @ts-ignore
    WCPayBenefits.__docgenInfo = { "description": "", "displayName": "WCPayBenefits", "props": { "isWooPayEligible": { "defaultValue": { value: "false" }, "description": "", "name": "isWooPayEligible", "required": false, "type": { "name": "boolean" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WCPayBenefits/WCPayBenefits.tsx#WCPayBenefits"] = { docgenInfo: WCPayBenefits.__docgenInfo, name: "WCPayBenefits", path: "../../packages/js/onboarding/src/components/WCPayBenefits/WCPayBenefits.tsx#WCPayBenefits" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WCPayBenefits/index.ts

;// ../../packages/js/onboarding/src/components/RecommendedRibbon/RecommendedRibbon.tsx
/* unused harmony import specifier */ var RecommendedRibbon_;
/* unused harmony import specifier */ var RecommendedRibbon_jsx;
/**
 * External dependencies
 */


const RecommendedRibbon = ({
  isLocalPartner = false
}) => {
  const text = isLocalPartner ? RecommendedRibbon_('Local Partner', 'woocommerce') : RecommendedRibbon_('Recommended', 'woocommerce');
  return /*#__PURE__*/RecommendedRibbon_jsx("div", {
    className: 'woocommerce-task-payment__recommended-ribbon',
    children: /*#__PURE__*/RecommendedRibbon_jsx("span", {
      children: text
    })
  });
};
try {
    // @ts-ignore
    RecommendedRibbon.displayName = "RecommendedRibbon";
    // @ts-ignore
    RecommendedRibbon.__docgenInfo = { "description": "", "displayName": "RecommendedRibbon", "props": { "isLocalPartner": { "defaultValue": { value: "false" }, "description": "", "name": "isLocalPartner", "required": false, "type": { "name": "boolean" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/RecommendedRibbon/RecommendedRibbon.tsx#RecommendedRibbon"] = { docgenInfo: RecommendedRibbon.__docgenInfo, name: "RecommendedRibbon", path: "../../packages/js/onboarding/src/components/RecommendedRibbon/RecommendedRibbon.tsx#RecommendedRibbon" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/RecommendedRibbon/index.ts

// EXTERNAL MODULE: ../../node_modules/.pnpm/gridicons@3.4.2_react@18.3.1/node_modules/gridicons/dist/notice-outline.js
var notice_outline = __webpack_require__("../../node_modules/.pnpm/gridicons@3.4.2_react@18.3.1/node_modules/gridicons/dist/notice-outline.js");
;// ../../packages/js/onboarding/src/components/SetupRequired.tsx
/* unused harmony import specifier */ var NoticeOutlineIcon;
/* unused harmony import specifier */ var SetupRequired_;
/* unused harmony import specifier */ var SetupRequired_Text;
/* unused harmony import specifier */ var SetupRequired_jsxs;
/* unused harmony import specifier */ var SetupRequired_jsx;
/**
 * External dependencies
 */





const SetupRequired = () => {
  return /*#__PURE__*/SetupRequired_jsxs("span", {
    className: "woocommerce-task-payment__setup_required",
    children: [/*#__PURE__*/SetupRequired_jsx(NoticeOutlineIcon, {}), /*#__PURE__*/SetupRequired_jsx(SetupRequired_Text, {
      variant: "small",
      size: "14",
      lineHeight: "20px",
      children: SetupRequired_('Setup required', 'woocommerce')
    })]
  });
};
try {
    // @ts-ignore
    SetupRequired.displayName = "SetupRequired";
    // @ts-ignore
    SetupRequired.__docgenInfo = { "description": "", "displayName": "SetupRequired", "props": {} };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/SetupRequired.tsx#SetupRequired"] = { docgenInfo: SetupRequired.__docgenInfo, name: "SetupRequired", path: "../../packages/js/onboarding/src/components/SetupRequired.tsx#SetupRequired" };
}
catch (__react_docgen_typescript_loader_error) { }
// EXTERNAL MODULE: ../../node_modules/.pnpm/@wordpress+components@30.6._3e0e7f1259ab8de23e09ab96db165893/node_modules/@wordpress/components/build-module/slot-fill/index.js + 8 modules
var slot_fill = __webpack_require__("../../node_modules/.pnpm/@wordpress+components@30.6._3e0e7f1259ab8de23e09ab96db165893/node_modules/@wordpress/components/build-module/slot-fill/index.js");
;// ../../packages/js/onboarding/src/components/WooPaymentGatewaySetup/WooPaymentGatewaySetup.tsx
/**
 * External dependencies
 */



/**
 * WooCommerce Payment Gateway setup.
 *
 * @slotFill WooPaymentGatewaySetup
 * @scope woocommerce-admin
 * @param {Object} props    React props.
 * @param {string} props.id Setup id.
 */
const WooPaymentGatewaySetup = ({
  id,
  ...props
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Fill */.SQ, {
  name: 'woocommerce_payment_gateway_setup_' + id,
  ...props
});
WooPaymentGatewaySetup.Slot = ({
  id,
  fillProps
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Slot */.DX, {
  name: 'woocommerce_payment_gateway_setup_' + id,
  fillProps: fillProps
});
try {
    // @ts-ignore
    WooPaymentGatewaySetup.displayName = "WooPaymentGatewaySetup";
    // @ts-ignore
    WooPaymentGatewaySetup.__docgenInfo = { "description": "WooCommerce Payment Gateway setup.", "displayName": "WooPaymentGatewaySetup", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooPaymentGatewaySetup/WooPaymentGatewaySetup.tsx#WooPaymentGatewaySetup"] = { docgenInfo: WooPaymentGatewaySetup.__docgenInfo, name: "WooPaymentGatewaySetup", path: "../../packages/js/onboarding/src/components/WooPaymentGatewaySetup/WooPaymentGatewaySetup.tsx#WooPaymentGatewaySetup" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Slot.displayName = "WooPaymentGatewaySetup.Slot";
    // @ts-ignore
    Slot.__docgenInfo = { "description": "", "displayName": "WooPaymentGatewaySetup.Slot", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "fillProps": { "defaultValue": null, "description": "", "name": "fillProps", "required": false, "type": { "name": "FillProps" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooPaymentGatewaySetup/WooPaymentGatewaySetup.tsx#WooPaymentGatewaySetup.Slot"] = { docgenInfo: WooPaymentGatewaySetup.Slot.__docgenInfo, name: "WooPaymentGatewaySetup.Slot", path: "../../packages/js/onboarding/src/components/WooPaymentGatewaySetup/WooPaymentGatewaySetup.tsx#WooPaymentGatewaySetup.Slot" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WooPaymentGatewaySetup/index.ts

;// ../../packages/js/onboarding/src/components/WooPaymentGatewayConfigure/WooPaymentGatewayConfigure.tsx
/**
 * External dependencies
 */



/**
 * WooCommerce Payment Gateway configuration
 *
 * @slotFill WooPaymentGatewayConfigure
 * @scope woocommerce-admin
 * @param {Object} props    React props.
 * @param {string} props.id gateway id.
 */
const WooPaymentGatewayConfigure = ({
  id,
  ...props
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Fill */.SQ, {
  name: 'woocommerce_payment_gateway_configure_' + id,
  ...props
});
WooPaymentGatewayConfigure.Slot = ({
  id,
  fillProps
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Slot */.DX, {
  name: 'woocommerce_payment_gateway_configure_' + id,
  fillProps: fillProps
});
try {
    // @ts-ignore
    WooPaymentGatewayConfigure.displayName = "WooPaymentGatewayConfigure";
    // @ts-ignore
    WooPaymentGatewayConfigure.__docgenInfo = { "description": "WooCommerce Payment Gateway configuration", "displayName": "WooPaymentGatewayConfigure", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooPaymentGatewayConfigure/WooPaymentGatewayConfigure.tsx#WooPaymentGatewayConfigure"] = { docgenInfo: WooPaymentGatewayConfigure.__docgenInfo, name: "WooPaymentGatewayConfigure", path: "../../packages/js/onboarding/src/components/WooPaymentGatewayConfigure/WooPaymentGatewayConfigure.tsx#WooPaymentGatewayConfigure" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Slot.displayName = "WooPaymentGatewayConfigure.Slot";
    // @ts-ignore
    Slot.__docgenInfo = { "description": "", "displayName": "WooPaymentGatewayConfigure.Slot", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "fillProps": { "defaultValue": null, "description": "", "name": "fillProps", "required": false, "type": { "name": "FillProps" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooPaymentGatewayConfigure/WooPaymentGatewayConfigure.tsx#WooPaymentGatewayConfigure.Slot"] = { docgenInfo: WooPaymentGatewayConfigure.Slot.__docgenInfo, name: "WooPaymentGatewayConfigure.Slot", path: "../../packages/js/onboarding/src/components/WooPaymentGatewayConfigure/WooPaymentGatewayConfigure.tsx#WooPaymentGatewayConfigure.Slot" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WooPaymentGatewayConfigure/index.ts

;// ../../packages/js/onboarding/src/components/WooOnboardingTaskListItem/WooOnboardingTaskListItem.tsx
/**
 * External dependencies
 */



/**
 * A Fill for adding Onboarding Task List items.
 *
 * @slotFill WooOnboardingTaskListItem
 * @scope woocommerce-tasks
 * @param {Object} props    React props.
 * @param {string} props.id Task id.
 */
const WooOnboardingTaskListItem = ({
  id,
  ...props
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Fill */.SQ, {
  name: 'woocommerce_onboarding_task_list_item_' + id,
  ...props
});
WooOnboardingTaskListItem.Slot = ({
  id,
  fillProps
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Slot */.DX, {
  name: 'woocommerce_onboarding_task_list_item_' + id,
  fillProps: fillProps
});
try {
    // @ts-ignore
    WooOnboardingTaskListItem.displayName = "WooOnboardingTaskListItem";
    // @ts-ignore
    WooOnboardingTaskListItem.__docgenInfo = { "description": "A Fill for adding Onboarding Task List items.", "displayName": "WooOnboardingTaskListItem", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTaskListItem/WooOnboardingTaskListItem.tsx#WooOnboardingTaskListItem"] = { docgenInfo: WooOnboardingTaskListItem.__docgenInfo, name: "WooOnboardingTaskListItem", path: "../../packages/js/onboarding/src/components/WooOnboardingTaskListItem/WooOnboardingTaskListItem.tsx#WooOnboardingTaskListItem" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Slot.displayName = "WooOnboardingTaskListItem.Slot";
    // @ts-ignore
    Slot.__docgenInfo = { "description": "", "displayName": "WooOnboardingTaskListItem.Slot", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "fillProps": { "defaultValue": null, "description": "", "name": "fillProps", "required": false, "type": { "name": "FillProps" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTaskListItem/WooOnboardingTaskListItem.tsx#WooOnboardingTaskListItem.Slot"] = { docgenInfo: WooOnboardingTaskListItem.Slot.__docgenInfo, name: "WooOnboardingTaskListItem.Slot", path: "../../packages/js/onboarding/src/components/WooOnboardingTaskListItem/WooOnboardingTaskListItem.tsx#WooOnboardingTaskListItem.Slot" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WooOnboardingTaskListItem/index.ts

;// ../../packages/js/onboarding/src/components/WooOnboardingTaskListHeader/WooOnboardingTaskListHeader.tsx
/**
 * External dependencies
 */



/**
 * A Fill for adding Onboarding Task List headers.
 *
 * @slotFill WooOnboardingTaskListHeader
 * @scope woocommerce-tasks
 * @param {Object} props    React props.
 * @param {string} props.id Task id.
 */
const WooOnboardingTaskListHeader = ({
  id,
  ...props
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Fill */.SQ, {
  name: 'woocommerce_onboarding_task_list_header_' + id,
  ...props
});
WooOnboardingTaskListHeader.Slot = ({
  id,
  fillProps
}) => /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Slot */.DX, {
  name: 'woocommerce_onboarding_task_list_header_' + id,
  fillProps: fillProps
});
try {
    // @ts-ignore
    WooOnboardingTaskListHeader.displayName = "WooOnboardingTaskListHeader";
    // @ts-ignore
    WooOnboardingTaskListHeader.__docgenInfo = { "description": "A Fill for adding Onboarding Task List headers.", "displayName": "WooOnboardingTaskListHeader", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "children": { "defaultValue": null, "description": "Children elements or render function.", "name": "children", "required": false, "type": { "name": "FillChildren" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTaskListHeader/WooOnboardingTaskListHeader.tsx#WooOnboardingTaskListHeader"] = { docgenInfo: WooOnboardingTaskListHeader.__docgenInfo, name: "WooOnboardingTaskListHeader", path: "../../packages/js/onboarding/src/components/WooOnboardingTaskListHeader/WooOnboardingTaskListHeader.tsx#WooOnboardingTaskListHeader" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Slot.displayName = "WooOnboardingTaskListHeader.Slot";
    // @ts-ignore
    Slot.__docgenInfo = { "description": "", "displayName": "WooOnboardingTaskListHeader.Slot", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "children": { "defaultValue": null, "description": "Children elements or render function.", "name": "children", "required": false, "type": { "name": "FillChildren" } }, "fillProps": { "defaultValue": null, "description": "", "name": "fillProps", "required": false, "type": { "name": "FillProps" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTaskListHeader/WooOnboardingTaskListHeader.tsx#WooOnboardingTaskListHeader.Slot"] = { docgenInfo: WooOnboardingTaskListHeader.Slot.__docgenInfo, name: "WooOnboardingTaskListHeader.Slot", path: "../../packages/js/onboarding/src/components/WooOnboardingTaskListHeader/WooOnboardingTaskListHeader.tsx#WooOnboardingTaskListHeader.Slot" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WooOnboardingTaskListHeader/index.ts

// EXTERNAL MODULE: ../../packages/js/tracks/src/index.ts + 1 modules
var src = __webpack_require__("../../packages/js/tracks/src/index.ts");
;// ../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx
/**
 * External dependencies
 */




/**
 * Internal dependencies
 *
 * @param {string} taskId  Task id.
 * @param {string} variant The variant of the task.
 */

const trackView = async (taskId, variant) => {
  const activePlugins = wp.data.select('wc/admin/plugins').getActivePlugins();
  const installedPlugins = wp.data.select('wc/admin/plugins').getInstalledPlugins();
  const isJetpackConnected = wp.data.select('wc/admin/plugins').isJetpackConnected() || false;
  (0,src/* recordEvent */.yM)('task_view', {
    task_name: taskId,
    variant,
    wcs_installed: installedPlugins.includes('woocommerce-services'),
    wcs_active: activePlugins.includes('woocommerce-services'),
    jetpack_installed: installedPlugins.includes('jetpack'),
    jetpack_active: activePlugins.includes('jetpack'),
    jetpack_connected: isJetpackConnected
  });
};
/**
 * A Fill for adding Onboarding tasks.
 *
 * @slotFill WooOnboardingTask
 * @scope woocommerce-tasks
 * @param {Object} props           React props.
 * @param {string} [props.variant] The variant of the task.
 * @param {Object} props.children  React component children
 * @param {string} props.id        Task id.
 */
const WooOnboardingTask = ({
  id,
  ...props
}) => {
  return /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Fill */.SQ, {
    name: 'woocommerce_onboarding_task_' + id,
    ...props
  });
};
WooOnboardingTask.Slot = ({
  id,
  fillProps
}) => {
  // The Slot is a React component and this hook works as expected.
  // eslint-disable-next-line react-hooks/rules-of-hooks
  (0,react.useEffect)(() => {
    void trackView(id);
  }, [id]);
  return /*#__PURE__*/(0,jsx_runtime.jsx)(slot_fill/* Slot */.DX, {
    name: 'woocommerce_onboarding_task_' + id,
    fillProps: fillProps
  });
};

try {
    // @ts-ignore
    trackView.displayName = "trackView";
    // @ts-ignore
    trackView.__docgenInfo = { "description": "Internal dependencies", "displayName": "trackView", "props": {} };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx#trackView"] = { docgenInfo: trackView.__docgenInfo, name: "trackView", path: "../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx#trackView" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    WooOnboardingTask.displayName = "WooOnboardingTask";
    // @ts-ignore
    WooOnboardingTask.__docgenInfo = { "description": "A Fill for adding Onboarding tasks.", "displayName": "WooOnboardingTask", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "variant": { "defaultValue": null, "description": "", "name": "variant", "required": false, "type": { "name": "string" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx#WooOnboardingTask"] = { docgenInfo: WooOnboardingTask.__docgenInfo, name: "WooOnboardingTask", path: "../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx#WooOnboardingTask" };
}
catch (__react_docgen_typescript_loader_error) { }
try {
    // @ts-ignore
    Slot.displayName = "WooOnboardingTask.Slot";
    // @ts-ignore
    Slot.__docgenInfo = { "description": "", "displayName": "WooOnboardingTask.Slot", "props": { "id": { "defaultValue": null, "description": "", "name": "id", "required": true, "type": { "name": "string" } }, "fillProps": { "defaultValue": null, "description": "", "name": "fillProps", "required": true, "type": { "name": "FillProps | undefined" } } } };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx#WooOnboardingTask.Slot"] = { docgenInfo: WooOnboardingTask.Slot.__docgenInfo, name: "WooOnboardingTask.Slot", path: "../../packages/js/onboarding/src/components/WooOnboardingTask/WooOnboardingTask.tsx#WooOnboardingTask.Slot" };
}
catch (__react_docgen_typescript_loader_error) { }
;// ../../packages/js/onboarding/src/components/WooOnboardingTask/index.ts

// EXTERNAL MODULE: ../../node_modules/.pnpm/string-similarity@4.0.4/node_modules/string-similarity/src/index.js
var string_similarity_src = __webpack_require__("../../node_modules/.pnpm/string-similarity@4.0.4/node_modules/string-similarity/src/index.js");
;// ../../packages/js/onboarding/src/utils/countries/location-mapping.ts
/**
 * External dependencies
 */


/**
 * Internal dependencies
 */

/**
 * This file is used to map a location to a WC region label
 * so that we can find the correct country option
 * since WPCOM geolocation returns a different
 * region or city name.
 */

// Key is the country code, value is an object with keys as region/city names and values as WC region labels.
const MAPPING = {
  PH: {
    'National Capital Region': (0,build_module.__)('Metro Manila', 'woocommerce')
  },
  IT: {
    Rome: (0,build_module.__)('Roma', 'woocommerce')
  }
};

/**
 * Returns a WC mapping region name for the given country, region and city.
 */
const getMappingRegion = ({
  country_short: countryCode,
  region = '',
  city = ''
}) => {
  if (!countryCode) {
    return null;
  }
  const countryMapping = MAPPING[countryCode];
  if (!countryMapping) {
    return null;
  }
  const regionMapping = countryMapping[region];
  if (regionMapping) {
    return regionMapping;
  }
  const cityMapping = countryMapping[city];
  if (cityMapping) {
    return cityMapping;
  }
  return null;
};
/* harmony default export */ const location_mapping = ((/* unused pure expression or super */ null && (MAPPING)));
;// ../../packages/js/onboarding/src/utils/countries/index.ts
/**
 * External dependencies
 */


/**
 * Internal dependencies
 */


/**
 * Country state option.
 */

/**
 * Returns a country option for the given location.
 */
const findCountryOption = (countryStateOptions, location, minimumSimilarity = 0.7) => {
  if (!location) {
    return null;
  }
  let match = null;
  let matchSimilarity = minimumSimilarity;
  // eslint-disable-next-line @wordpress/no-unused-vars-before-return -- don't want to put this inside the loop
  const mappingRegion = getMappingRegion(location);
  for (const option of countryStateOptions) {
    // Country matches exactly.
    if (option.key === location.country_short) {
      return option;
    }

    // Countries have regions such as 'US:CA'.
    const countryCode = option.key.split(':')[0];
    if (countryCode === location.country_short && option.label.includes('—')) {
      // WP GEO API Returns regions without accents.
      // Remove accents from the region to compare.
      // Málaga -> Malaga
      const wcRegion = option.label.split('—')[1].trim();

      // Region matches exactly with mapping.
      if (mappingRegion === wcRegion) {
        return option;
      }
      if (wcRegion.localeCompare(location.region || '', 'en', {
        sensitivity: 'base'
      }) === 0 || wcRegion.localeCompare(location.city || '', 'en', {
        sensitivity: 'base'
      }) === 0) {
        return option;
      }

      // Find the region with the highest similarity.
      const similarity = Math.max(string_similarity_src.compareTwoStrings(wcRegion, location.region || ''), string_similarity_src.compareTwoStrings(wcRegion, location.city || ''));
      if (similarity >= matchSimilarity) {
        match = option;
        matchSimilarity = similarity;
      }
    }
  }
  return match;
};

/**
 * Returns just the country portion of a country:state string that is delimited with a colon.
 *
 * @param countryPossiblyWithState Country string that may or may not have a state. e.g 'US:CA', 'UG:UG312'
 * @return Just the country portion of the string, or undefined if input is undefined. e.g 'US', 'UG'
 */
const getCountry = countryPossiblyWithState => countryPossiblyWithState?.split(':')[0] ?? undefined;
// EXTERNAL MODULE: ../../packages/js/onboarding/src/components/Loader/index.ts + 2 modules
var Loader = __webpack_require__("../../packages/js/onboarding/src/components/Loader/index.ts");
;// ../../packages/js/onboarding/src/index.ts














/***/ },

/***/ "../../packages/js/tracks/src/index.ts"
(__unused_webpack_module, __webpack_exports__, __webpack_require__) {


// EXPORTS
__webpack_require__.d(__webpack_exports__, {
  yM: () => (/* binding */ recordEvent)
});

// UNUSED EXPORTS: bumpStat, queueRecordEvent, recordPageView

// EXTERNAL MODULE: ../../node_modules/.pnpm/debug@4.4.3_supports-color@10.2.2/node_modules/debug/src/browser.js
var browser = __webpack_require__("../../node_modules/.pnpm/debug@4.4.3_supports-color@10.2.2/node_modules/debug/src/browser.js");
var browser_default = /*#__PURE__*/__webpack_require__.n(browser);
;// ../../packages/js/tracks/src/stats.ts
/**
 * External dependencies
 */


/**
 * Internal dependencies
 */


/**
 * Module variables
 */
const tracksDebug = browser_default()('wc-admin:tracks:stats');
const GROUP_PREFIX = 'x_woocommerce-';

/**
 * Builds a query parameters from the given group and name parameters.
 *
 * This will automatically add the prefix `x_woocommerce-` to the group name.
 *
 * @param {Record<string, string> | string} group  - The group of stats or a single stat name.
 * @param {string}                          [name] - The name of the stat if group is a string.
 *
 * @return {URLSearchParams} The constructed query.
 */
function buildQueryParams(group, name) {
  const params = new URLSearchParams();
  params.append('v', 'wpcom-no-pv');
  if (typeof group !== 'object') {
    params.append(`${GROUP_PREFIX}${group}`, name);
  } else {
    Object.entries(group).forEach(([key, value]) => {
      params.append(`${GROUP_PREFIX}${key}`, value);
    });
  }

  // Add a random number to the query string to avoid caching.
  params.append('t', Math.random().toString());
  return params;
}

/**
 * Bumps a stat or group of stats.
 *
 * @param {Record<string, string> | string} group  - The group of stats or a single stat name.
 * @param {string}                          [name] - The name of the stat if group is a string.
 * @return {boolean} True if the stat was successfully bumped, false otherwise.
 */
function bumpStat(group, name = '') {
  if (typeof group === 'object') {
    tracksDebug('Bumping stats %o', group);
  } else {
    tracksDebug('Bumping stat %s:%s', group, name);
    if (!name) {
      tracksDebug('No stat name provided for group %s', group);
      return false;
    }
  }
  const shouldBumpStat = !(/* inlined export .isDevelopmentMode */false) && !!window.wcTracks && !!window.wcTracks.isEnabled;
  if (!shouldBumpStat) {
    return false;
  }
  const params = buildQueryParams(group, name);
  new window.Image().src = `${document.location.protocol}//pixel.wp.com/g.gif?${params.toString()}`;
  return true;
}
;// ../../packages/js/tracks/src/index.ts
/**
 * External dependencies
 */


/**
 * Internal dependencies
 */



/**
 * Module variables
 */
const src_tracksDebug = browser_default()('wc-admin:tracks');
const isRecordEventArgs = args => {
  return args.length === 2 && typeof args[0] === 'string';
};

/**
 * Record an event to Tracks
 *
 * @param {string} eventName       The name of the event to record, don't include the wcadmin_ prefix
 * @param {Object} eventProperties event properties to include in the event
 */
function recordEvent(eventName, eventProperties) {
  src_tracksDebug('recordevent %s %o', 'wcadmin_' + eventName, eventProperties, {
    _tqk: window._tkq,
    shouldRecord: !(/* inlined export .isDevelopmentMode */false) && !!window._tkq && !!window.wcTracks && !!window.wcTracks.isEnabled
  });
  if (!window.wcTracks || typeof window.wcTracks.recordEvent !== 'function') {
    return false;
  }
  if ((/* inlined export .isDevelopmentMode */false)) {
    window.wcTracks.validateEvent(eventName, eventProperties);
    return false;
  }
  window.wcTracks.recordEvent(eventName, eventProperties);
}
const tracksQueue = (/* unused pure expression or super */ null && ({
  localStorageKey() {
    return 'tracksQueue';
  },
  clear() {
    if (!window.localStorage) {
      return;
    }
    window.localStorage.removeItem(tracksQueue.localStorageKey());
  },
  get() {
    if (!window.localStorage) {
      return [];
    }
    const items = window.localStorage.getItem(tracksQueue.localStorageKey());
    const parsedJSONItems = items ? JSON.parse(items) : [];
    const arrayItems = Array.isArray(parsedJSONItems) ? parsedJSONItems : [];
    return arrayItems;
  },
  add(...args) {
    if (!window.localStorage) {
      // If unable to queue, run it now.
      src_tracksDebug('Unable to queue, running now', {
        args
      });
      if (isRecordEventArgs(args)) {
        recordEvent(...args);
      } else {
        src_tracksDebug('Invalid args', args);
      }
      return;
    }
    let items = tracksQueue.get();
    const newItem = {
      args
    };
    items.push(newItem);
    items = items.slice(-100); // Upper limit.

    src_tracksDebug('Adding new item to queue.', newItem);
    window.localStorage.setItem(tracksQueue.localStorageKey(), JSON.stringify(items));
  },
  process() {
    if (!window.localStorage) {
      return; // Not possible.
    }
    const items = tracksQueue.get();
    tracksQueue.clear();
    src_tracksDebug('Processing items in queue.', items);
    items.forEach(item => {
      if (typeof item === 'object') {
        src_tracksDebug('Processing item in queue.', item);
        const args = item.args;
        if (isRecordEventArgs(args)) {
          recordEvent(...args);
        } else {
          src_tracksDebug('Invalid item args', item.args);
        }
      }
    });
  }
}));

/**
 * Queue a tracks event.
 *
 * This allows you to delay tracks  events that would otherwise cause a race condition.
 * For example, when we trigger `wcadmin_tasklist_appearance_continue_setup` we're simultaneously moving the user to a new page via
 * `window.location`. This is an example of a race condition that should be avoided by enqueueing the event,
 * and therefore running it on the next pageview.
 *
 * @param {string} eventName       The name of the event to record, don't include the wcadmin_ prefix
 * @param {Object} eventProperties event properties to include in the event
 */

function queueRecordEvent(eventName, eventProperties) {
  tracksQueue.add(eventName, eventProperties);
}

/**
 * Record a page view to Tracks
 *
 * @param {string} path            the page/path to record a page view for
 * @param {Object} extraProperties extra event properties to include in the event
 */

function recordPageView(path, extraProperties) {
  if (!path) {
    return;
  }
  recordEvent('page_view', {
    path,
    ...extraProperties
  });

  // Process queue.
  tracksQueue.process();
}

/***/ },

/***/ "../../plugins/woocommerce/client/admin/client/core-profiler/stories/WithSetupWizardLayout.tsx"
(__unused_webpack_module, __webpack_exports__, __webpack_require__) {

/* harmony import */ var react_jsx_runtime__WEBPACK_IMPORTED_MODULE_0__ = __webpack_require__("../../node_modules/.pnpm/react@18.3.1/node_modules/react/jsx-runtime.js");

const WithSetupWizardLayout = Story => {
  return /*#__PURE__*/(0,react_jsx_runtime__WEBPACK_IMPORTED_MODULE_0__.jsx)("div", {
    className: "woocommerce-profile-wizard__body woocommerce-admin-full-screen",
    children: /*#__PURE__*/(0,react_jsx_runtime__WEBPACK_IMPORTED_MODULE_0__.jsx)(Story, {})
  });
};
try {
    // @ts-ignore
    WithSetupWizardLayout.displayName = "WithSetupWizardLayout";
    // @ts-ignore
    WithSetupWizardLayout.__docgenInfo = { "description": "", "displayName": "WithSetupWizardLayout", "props": {} };
    // @ts-ignore
    if (typeof STORYBOOK_REACT_CLASSES !== "undefined")
        // @ts-ignore
        STORYBOOK_REACT_CLASSES["../../plugins/woocommerce/client/admin/client/core-profiler/stories/WithSetupWizardLayout.tsx#WithSetupWizardLayout"] = { docgenInfo: WithSetupWizardLayout.__docgenInfo, name: "WithSetupWizardLayout", path: "../../plugins/woocommerce/client/admin/client/core-profiler/stories/WithSetupWizardLayout.tsx#WithSetupWizardLayout" };
}
catch (__react_docgen_typescript_loader_error) { }
/* harmony export */ __webpack_require__.d(__webpack_exports__, [
/* harmony export */   "b", 0, /* binding */ WithSetupWizardLayout
/* harmony export */ ]);


/***/ }

}]);